<?php

namespace App\Support\Sync;

use App\Models\SyncOutboxLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

/**
 * Picks the next lines to send (push) or hand out (pull): in id order, up to
 * `sync.batch_lines` lines / `sync.batch_bytes`, and never splitting the
 * lines of one save (group) across two batches. A single save larger than
 * the limits goes whole in its own batch.
 */
class SyncBatch
{
    /**
     * @param  Builder  $query  outbox lines still to go, any order (ordered here)
     * @return array{lines: list<array>, more: bool, missing: array<int,string>}
     */
    public static function take(Builder $query): array
    {
        $limit = (int) config('sync.batch_lines');
        $maxBytes = (int) config('sync.batch_bytes');

        $candidates = (clone $query)->orderBy('id')->limit($limit)->get();
        $last = $candidates->last();
        if ($last && $last->group_id) {
            $rest = (clone $query)->where('group_id', $last->group_id)->where('id', '>', $last->id)->orderBy('id')->get();
            $candidates = $candidates->concat($rest);
        }

        $lines = [];
        $missing = [];
        $bytes = 0;
        $cut = false;
        foreach ($candidates->values() as $i => $line) {
            [$entry, $size, $missingPath] = self::entry($line);
            if ($lines !== [] && $bytes + $size > $maxBytes) {
                $cut = true;
                // Don't leave half a save behind: drop this save's lines already taken…
                $group = $line->group_id;
                if ($group !== null) {
                    while ($lines !== [] && ($lines[count($lines) - 1]['group_id'] ?? null) === $group) {
                        $dropped = array_pop($lines);
                        unset($missing[$dropped['id']]);
                    }
                }
                // …unless that save is all there is: then it goes whole, over the limit.
                if ($lines === [] && $group !== null) {
                    foreach ($candidates as $member) {
                        if ($member->group_id === $group) {
                            [$e, , $m] = self::entry($member);
                            $lines[] = $e;
                            if ($m !== null) {
                                $missing[$member->id] = $m;
                            }
                        }
                    }
                }
                break;
            }
            $lines[] = $entry;
            if ($missingPath !== null) {
                $missing[$line->id] = $missingPath;
            }
            $bytes += $size;
        }

        $lastSent = $lines === [] ? 0 : max(array_column($lines, 'id'));
        $more = $cut || (clone $query)->where('id', '>', $lastSent)->exists();

        return ['lines' => $lines, 'more' => $more, 'missing' => $missing];
    }

    /** @return array{0: array, 1: int, 2: ?string} [wire entry, size in bytes, missing file path] */
    private static function entry(SyncOutboxLine $line): array
    {
        $entry = [
            'id' => $line->id,
            'table_name' => $line->table_name,
            'record_id' => $line->record_id,
            'operation' => $line->operation,
            'payload' => $line->payload === null ? null : json_decode($line->payload, true),
            'changed_columns' => $line->changed_columns === null ? null : json_decode($line->changed_columns, true),
            'changed_at' => $line->changed_at === null ? null : SyncClock::normalize((string) $line->getRawOriginal('changed_at')),
            'group_id' => $line->group_id,
        ];
        $size = strlen((string) $line->payload);
        $missing = null;
        if ($line->has_file && $line->operation === 'upsert') {
            $path = (string) ($entry['payload']['file_path'] ?? '');
            $disk = Storage::disk('evidence');
            if ($path !== '' && $disk->exists($path)) {
                $content = $disk->get($path);
                $entry['file'] = ['path' => $path, 'base64' => base64_encode($content), 'sha256' => hash('sha256', $content)];
                $size += (int) (strlen($content) * 4 / 3);
            } else {
                $missing = $path;
            }
        }

        return [$entry, $size, $missing];
    }
}
