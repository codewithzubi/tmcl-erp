<?php

namespace App\Support\Sync;

use App\Models\EventLog;
use Illuminate\Support\Facades\DB;

/**
 * What the admin sees when the two sides disagreed: an Event Log entry
 * (module "Sync") for every case, and for lines that could not be applied
 * at all a stored copy (`sync_conflicts`) that `sync:retry` can apply later.
 */
class SyncConflicts
{
    /** Lines that could not be applied (kept, not lost). */
    public static function park(string $origin, ?string $groupId, array $lines, string $reason): void
    {
        DB::table('sync_conflicts')->insert([ // sync: recorded (never synced)
            'origin' => $origin,
            'group_id' => $groupId,
            'lines' => json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'reason' => mb_substr($reason, 0, 2000),
            'created_at' => now(),
        ]);
        $first = $lines[0] ?? [];
        self::log('Sync Conflict', (string) ($first['record_id'] ?? ''), sprintf(
            'Not applied (from %s): %s #%s%s — %s',
            $origin, $first['table_name'] ?? '?', $first['record_id'] ?? '?',
            count($lines) > 1 ? ' and '.(count($lines) - 1).' more change(s) of the same save' : '',
            $reason,
        ));
    }

    /** A field the other side changed earlier than this side: this side's value stays. */
    public static function lost(string $origin, string $table, int $id, array $fields, array $incoming, array $kept): void
    {
        $secret = config('sync.secret_columns', []);
        $parts = [];
        foreach ($fields as $field) {
            $parts[] = in_array($field, $secret, true)
                ? $field
                : sprintf('%s: kept "%s", not "%s"', $field, self::short($kept[$field] ?? null), self::short($incoming[$field] ?? null));
        }
        self::log('Sync Changed Later', (string) $id, sprintf(
            '%s #%d was changed later on this side; the earlier change from %s was not applied (%s)',
            $table, $id, $origin, implode('; ', $parts),
        ));
    }

    /** An edit from the other side for a row deleted here: the delete wins. */
    public static function editOfDeleted(string $origin, string $table, int $id): void
    {
        self::log('Sync Deleted', (string) $id, "{$table} #{$id} was deleted on this side; the change from {$origin} was not applied (the delete wins)");
    }

    /** A rule that the two sides broke together (both changes are kept). */
    public static function rule(string $recordId, string $message): void
    {
        self::log('Sync Conflict', $recordId, $message);
    }

    private static function log(string $screen, string $recordId, string $message): void
    {
        EventLog::create([
            'module' => 'Sync',
            'screen' => $screen,
            'record_id' => $recordId,
            'action' => 'Update',
            'new_value' => mb_substr($message, 0, 5000),
            'logged_at' => now(),
        ]);
    }

    private static function short(mixed $value): string
    {
        $text = is_scalar($value) || $value === null ? (string) $value : json_encode($value);

        return mb_strlen($text) > 60 ? mb_substr($text, 0, 57).'...' : $text;
    }
}
