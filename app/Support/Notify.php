<?php

namespace App\Support;

use App\Models\AppNotification;
use App\Models\CarcassWeightRecord;
use App\Models\SlaughterRecord;
use App\Models\User;
use App\Support\Sync\SyncRole;
use Illuminate\Support\Collection;

/**
 * 15 Dec 2026 — bell notifications for the work itself (before only a
 * password change and a new laptop made one):
 *  - animals waiting for Supervisor Approval (one per Slaughter ID, kept up
 *    to date, marked read when nothing is waiting any more);
 *  - a piece weight typed / changed by hand (Edit);
 *  - anything deleted;
 *  - End Slaughter and Reopen.
 *
 * They go to every active user with Full Access or the Carcass Weight
 * "Approve" permission, except the person who did it.
 *
 * Collected during the request and written once at its end
 * (FlushNotifications middleware, inside the request's transaction), so a
 * bulk delete of 50 records gives one notification, and a request that
 * fails gives none. Rows copied by sync never make one (sync writes the
 * database directly, without model events): the server where the work was
 * done makes it, and sync carries it to the other server.
 */
class Notify
{
    /** @var array<string, array{category: string, title: string, lines: string[]}> */
    private static array $messages = [];

    /** @var array<int, true> Slaughter ids whose "waiting for approval" count may have changed. */
    private static array $approvalSlaughterIds = [];

    private const MAX_LINES = 10;

    public static function approvalMayHaveChanged(?int $slaughterRecordId): void
    {
        if ($slaughterRecordId) {
            self::$approvalSlaughterIds[$slaughterRecordId] = true;
        }
    }

    public static function handEdited(CarcassWeightRecord $record, string $piece, float $old, float $new, bool $wasLocked, ?string $reason, ?User $by): void
    {
        $who = $by?->name ?? 'Someone';
        $line = $wasLocked
            ? sprintf('%s changed the locked weight of piece %s of animal %s from %.2f kg to %.2f kg.', $who, $piece, self::animal($record), $old, $new)
            : sprintf('%s typed the weight of piece %s of animal %s by hand: %.2f kg (now locked).', $who, $piece, self::animal($record), $new);
        if ($reason) {
            $line .= ' Reason: '.$reason;
        }
        self::add('Alert', 'Weight changed by hand', $line);
    }

    public static function deleted(string $module, string $screen, ?string $recordId, ?string $detail, ?User $by = null): void
    {
        $who = ($by ?? auth()->user())?->name ?? 'Someone';
        $what = trim($screen) !== '' ? $screen : $module;
        $line = "{$who} deleted {$what}".($recordId ? " #{$recordId}" : '');
        $summary = self::shortDetail($detail);
        if ($summary !== '') {
            $line .= ': '.$summary;
        }
        self::add('Alert', "Deleted in {$module}", $line.'.');
    }

    public static function slaughterStatusChanged(SlaughterRecord $slaughter, string $from, string $to): void
    {
        $who = auth()->user()?->name ?? 'Someone';
        if ($to === 'Completed' && $from !== 'Completed') {
            self::add('Event', 'End Slaughter done', "{$who} ended Slaughter {$slaughter->animal_code}.");
        } elseif ($from === 'Completed' && $to !== 'Completed') {
            $by = $slaughter->reopened_by ?: $who;
            self::add('Event', 'Slaughter reopened', "{$by} reopened Slaughter {$slaughter->animal_code}.");
        }
    }

    /** Called at the end of a successful request. */
    public static function flush(): void
    {
        $messages = self::$messages;
        $slaughterIds = array_keys(self::$approvalSlaughterIds);
        self::reset();

        if (SyncRole::isMirror() || ($messages === [] && $slaughterIds === [])) {
            return;
        }

        $actorId = auth()->id();
        $recipients = self::recipients()->reject(fn (User $u) => $u->id === $actorId);

        foreach ($messages as $message) {
            $lines = $message['lines'];
            $more = count($lines) - self::MAX_LINES;
            $text = implode("\n", array_slice($lines, 0, self::MAX_LINES)).($more > 0 ? "\n…and {$more} more." : '');
            foreach ($recipients as $user) {
                AppNotification::create([
                    'user_id' => $user->id,
                    'category' => $message['category'],
                    'title' => $message['title'],
                    'description' => $text,
                ]);
            }
        }

        foreach ($slaughterIds as $slaughterId) {
            self::refreshApproval((int) $slaughterId, $recipients);
        }
    }

    public static function reset(): void
    {
        self::$messages = [];
        self::$approvalSlaughterIds = [];
    }

    /** Active users with Full Access or the Carcass Weight "Approve" permission. */
    public static function recipients(): Collection
    {
        return User::query()
            ->with('role')
            ->get()
            ->filter(function (User $u) {
                $p = $u->role?->permissions ?? [];

                return ($u->status ?? 'Active') === 'Active'
                    && (! empty($p['fullAccess'])
                        || ! empty($p['modules']['carcass-weight']['carcass-weight']['custom']['approve']));
            })
            ->values();
    }

    private static function refreshApproval(int $slaughterId, Collection $recipients): void
    {
        $code = SlaughterRecord::whereKey($slaughterId)->value('animal_code');
        if (! $code) {
            return;
        }
        $title = "Approval waiting: {$code}";
        $waiting = CarcassWeightRecord::query()
            ->where('slaughter_record_id', $slaughterId)
            ->where('in_progress', false)
            ->where(fn ($q) => $q->whereNull('supervisor_approval')->orWhere('supervisor_approval', 'Pending'))
            ->count();

        if ($waiting === 0) {
            // Nothing waiting any more: the old reminders are done.
            AppNotification::query()->where('title', $title)->where('read', false)->get()
                ->each(fn (AppNotification $n) => $n->update(['read' => true]));

            return;
        }

        $text = "{$waiting} animal(s) of Slaughter {$code} are waiting for Supervisor Approval.";
        foreach ($recipients as $user) {
            $existing = AppNotification::query()->where('user_id', $user->id)->where('title', $title)->latest('id')->first();
            if ($existing) {
                if ($existing->description !== $text || $existing->read) {
                    // Same reminder, new count: shown again at the top as unread.
                    $existing->forceFill(['description' => $text, 'read' => false, 'created_at' => now()])->save();
                }

                continue;
            }
            AppNotification::create([
                'user_id' => $user->id,
                'category' => 'Alert',
                'title' => $title,
                'description' => $text,
            ]);
        }
    }

    private static function add(string $category, string $title, string $line): void
    {
        $key = $category.'|'.$title;
        self::$messages[$key] ??= ['category' => $category, 'title' => $title, 'lines' => []];
        self::$messages[$key]['lines'][] = $line;
    }

    private static function animal(CarcassWeightRecord $record): string
    {
        $serial = explode('/', (string) $record->carcass_animal_id)[0];
        $code = SlaughterRecord::whereKey($record->slaughter_record_id)->value('animal_code');

        return $code ? "{$serial} (Slaughter {$code})" : (string) $record->carcass_animal_id;
    }

    private static function shortDetail(?string $detail): string
    {
        if ($detail === null || trim($detail) === '') {
            return '';
        }
        $json = json_decode($detail, true);
        if (is_array($json)) {
            $parts = [];
            foreach (['animal', 'carcass_animal_id', 'slaughter', 'animal_code', 'reason'] as $key) {
                if (! empty($json[$key]) && is_scalar($json[$key])) {
                    $parts[] = ($key === 'reason' ? 'reason ' : '').$json[$key];
                }
            }

            return mb_strimwidth(implode(', ', $parts), 0, 200, '…');
        }

        return mb_strimwidth(trim($detail), 0, 200, '…');
    }
}
