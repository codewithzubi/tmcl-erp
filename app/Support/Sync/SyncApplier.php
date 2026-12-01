<?php

namespace App\Support\Sync;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Puts outbox lines from the other server into this database. Used by the
 * online side (/sync/receive, lines from the factory) and by the factory
 * (sync:pull, lines from the online hub).
 *
 * Rules:
 * - Lines are written straight to the tables, without model events, so they
 *   never make an outbox line here (no loop).
 * - Per field, the later change wins (`changed_at`). Same moment: the
 *   factory's change wins, on both sides, so both end up the same.
 * - A delete wins over an edit; an edit of a row deleted here is not applied.
 * - Counter fields move by the line's delta (+/- kg).
 * - Lines of one save (same group) are applied together or not at all.
 *   A group that cannot be applied (database refuses it) is parked in
 *   `sync_conflicts` and the rest of the batch goes on.
 */
class SyncApplier
{
    /**
     * Check every line before touching anything.
     *
     * @return array{0: array<int, array{0:string,1:string}>, 1: ?array{0:array,1:string}}
     *         [files by line id, null] or [[], [bad line, reason]]
     */
    public static function check(array $lines): array
    {
        $files = [];
        foreach ($lines as $line) {
            $table = (string) ($line['table_name'] ?? '');
            if (! SyncOutbox::isSynced($table) || ! Schema::hasTable($table)) {
                return [[], [$line, "Table not allowed: {$table}"]];
            }
            $op = $line['operation'] ?? '';
            if (! in_array($op, ['upsert', 'delete', 'delta'], true)) {
                return [[], [$line, "Unknown operation: {$op}"]];
            }
            if ($op !== 'delete' && empty($line['payload'])) {
                return [[], [$line, ucfirst($op).' without payload']];
            }
            if ($op === 'delta' && ! in_array($line['payload']['column'] ?? null, SyncOutbox::counters($table), true)) {
                return [[], [$line, 'Delta on a field that is not a counter']];
            }
            if (! empty($line['file'])) {
                $file = $line['file'];
                $path = (string) ($file['path'] ?? '');
                $bytes = base64_decode((string) ($file['base64'] ?? ''), true);
                if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/') || str_contains($path, ':') || str_contains($path, chr(92))) {
                    return [[], [$line, 'Bad file path']];
                }
                if ($bytes === false || ! hash_equals((string) ($file['sha256'] ?? ''), hash('sha256', $bytes))) {
                    return [[], [$line, 'File checksum does not match']];
                }
                $files[$line['id']] = [$path, $bytes];
            }
        }

        return [$files, null];
    }

    /**
     * Apply checked lines, in order, inside the caller's transaction.
     * $origin = where the lines come from ("factory" or "hub").
     *
     * @return int number of groups parked as conflicts
     */
    public static function applyBatch(array $lines, array $files, string $origin): int
    {
        $parked = 0;
        foreach (self::groups($lines) as $group) {
            try {
                DB::transaction(function () use ($group, $files, $origin) { // savepoint: this group only
                    foreach ($group as $line) {
                        self::applyLine($line, $origin);
                    }
                    $groupFiles = array_intersect_key($files, array_flip(array_column($group, 'id')));
                    self::writeFiles($groupFiles);
                    SyncRules::afterGroup($group);
                });
            } catch (Throwable $e) {
                $parked++;
                SyncConflicts::park($origin, $group[0]['group_id'] ?? null, $group, self::safeMessage($e));
            }
        }

        return $parked;
    }

    /** One line: upsert / delete / delta, by id. */
    public static function applyLine(array $line, string $origin = 'factory'): void
    {
        $table = (string) $line['table_name'];
        $id = (int) $line['record_id'];
        $at = SyncClock::normalize($line['changed_at'] ?? null);

        if ($line['operation'] === 'delete') {
            DB::table($table)->where('id', $id)->delete(); // sync: recorded (applies the other side's line)
            SyncRowTimes::tombstone($table, $id, $at ?? SyncClock::now());

            return;
        }

        if ($line['operation'] === 'delta') {
            $column = (string) $line['payload']['column'];
            $delta = sprintf('%.4F', (float) $line['payload']['delta']); // a plain number, never text from the line
            DB::table($table)->where('id', $id)->update([ // sync: recorded (applies the other side's line)
                $column => DB::raw('GREATEST(0, ROUND(`'.str_replace('`', '', $column).'` + ('.$delta.'), 2))'),
            ]);

            return;
        }

        $payload = $line['payload'];
        $payload['id'] = $id;
        $existing = DB::table($table)->where('id', $id)->first();

        if ($existing === null) {
            if (SyncRowTimes::isDeleted($table, $id)) {
                SyncConflicts::editOfDeleted($origin, $table, $id);

                return;
            }
            DB::table($table)->insert($payload); // sync: recorded (applies the other side's line)
            SyncRowTimes::touch($table, $id, array_keys($payload), $at ?? SyncClock::now());

            return;
        }

        $existing = (array) $existing;
        $columns = isset($line['changed_columns']) && is_array($line['changed_columns'])
            ? $line['changed_columns']
            : array_keys($payload);
        $columns = array_values(array_diff(
            array_intersect($columns, array_keys($payload), array_keys($existing)),
            ['id'], SyncOutbox::counters($table),
        ));

        $times = SyncRowTimes::get($table, $id);
        $update = [];
        $lost = [];
        foreach ($columns as $column) {
            $local = $times[$column] ?? null;
            if (self::incomingWins($at, $local, $origin)) {
                $update[$column] = $payload[$column];
            } elseif ($payload[$column] != $existing[$column]) {
                $lost[] = $column;
            }
        }

        if ($update !== []) {
            DB::table($table)->where('id', $id)->update($update); // sync: recorded (applies the other side's line)
            SyncRowTimes::touch($table, $id, array_keys($update), $at ?? SyncClock::now());
        }
        $lost = array_values(array_diff($lost, ['updated_at']));
        if ($lost !== []) {
            SyncConflicts::lost($origin, $table, $id, $lost, $payload, $existing);
        }
    }

    /** Later change wins; same moment → the factory's change wins (on both sides). */
    public static function incomingWins(?string $incoming, ?string $local, string $origin): bool
    {
        if ($incoming === null || $local === null) {
            return true; // no time known (older line or field never changed here): take it
        }
        if ($incoming !== $local) {
            return $incoming > $local;
        }

        return $origin === 'factory';
    }

    /** @param array<int, array{0:string,1:string}> $files */
    public static function writeFiles(array $files): void
    {
        foreach ($files as [$path, $bytes]) {
            if (! Storage::disk('evidence')->put($path, $bytes)) {
                throw new RuntimeException("Could not write file {$path}");
            }
        }
    }

    /** Never echo SQL with row values (a users row carries the password hash). */
    public static function safeMessage(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            $driver = (string) ($e->errorInfo[2] ?? 'Database error');
            $driver = preg_replace("/Duplicate entry '.*?' for key/s", 'Duplicate entry for key', $driver);

            return 'SQLSTATE['.$e->getCode().']: '.$driver;
        }

        return $e->getMessage();
    }

    /** Consecutive lines with the same group id; a line without a group stands alone. */
    private static function groups(array $lines): array
    {
        $groups = [];
        $last = null;
        foreach ($lines as $line) {
            $g = $line['group_id'] ?? null;
            if ($g !== null && $g === $last && $groups !== []) {
                $groups[count($groups) - 1][] = $line;
            } else {
                $groups[] = [$line];
            }
            $last = $g;
        }

        return $groups;
    }
}
