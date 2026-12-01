<?php

namespace App\Support\Sync;

use Illuminate\Support\Facades\DB;

/**
 * Writes one outbox line per changed row. Called inside the same DB
 * transaction as the save, so a rolled-back save leaves no line.
 * Does nothing unless this server sends its changes (source, factory, hub).
 *
 * Each line says which fields changed and when (`changed_columns`,
 * `changed_at`); the same time is kept here per field (`sync_row_times`),
 * so a line from the other side only wins a field it changed later.
 */
class SyncOutbox
{
    public static function isSynced(string $table): bool
    {
        return ! in_array($table, config('sync.never_synced', []), true);
    }

    /** Counter fields of a table (moved by +/-, see config sync.counters). */
    public static function counters(string $table): array
    {
        return config('sync.counters.'.$table, []);
    }

    /**
     * One upsert line per id with the row as stored now; a missing row
     * becomes a delete line. $columns = the fields that changed (null = all).
     */
    public static function recordRows(string $table, array $ids, ?array $columns = null): void
    {
        if (! SyncRole::recordsChanges() || ! self::isSynced($table)) {
            return;
        }

        foreach (array_unique($ids) as $id) {
            $row = DB::table($table)->where('id', $id)->first();
            if ($row === null) {
                self::recordDelete($table, (int) $id);

                continue;
            }
            $all = (array) $row;
            $changed = $columns === null ? array_keys($all) : array_values(array_intersect($columns, array_keys($all)));
            // Counters travel as deltas, never as a whole value — except when
            // the row is new (the other side has no value to add to).
            if ($columns !== null) {
                $changed = array_values(array_diff($changed, self::counters($table)));
            }
            if ($columns !== null && array_diff($changed, ['updated_at']) === []) {
                continue; // nothing but the timestamp changed
            }
            $payload = json_encode($all, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $at = SyncClock::now();
            self::insertLine($table, (int) $id, 'upsert', $payload, $changed, $at);
            SyncRowTimes::touch($table, (int) $id, $changed, $at);
        }
    }

    /** A model was updated: the changed fields go as one line, counters as deltas. */
    public static function recordModelUpdate(\Illuminate\Database\Eloquent\Model $model): void
    {
        $table = $model->getTable();
        $changes = array_keys($model->getChanges());
        foreach (array_intersect($changes, self::counters($table)) as $column) {
            // In the "updated" event the original is still the value before the save.
            self::recordDelta($table, (int) $model->getKey(), $column,
                round((float) $model->getAttribute($column) - (float) $model->getOriginal($column), 4));
        }
        self::recordRows($table, [$model->getKey()], $changes);
    }

    /** A counter field moved by $delta (e.g. +800 kg on a cold storage unit). */
    public static function recordDelta(string $table, int $id, string $column, float $delta): void
    {
        if (! SyncRole::recordsChanges() || ! self::isSynced($table) || $delta == 0.0) {
            return;
        }
        $payload = json_encode(['column' => $column, 'delta' => $delta], JSON_THROW_ON_ERROR);
        self::insertLine($table, $id, 'delta', $payload, [$column], SyncClock::now());
    }

    public static function recordDelete(string $table, int $id): void
    {
        if (! SyncRole::recordsChanges() || ! self::isSynced($table)) {
            return;
        }
        $at = SyncClock::now();
        self::insertLine($table, $id, 'delete', null, null, $at);
        SyncRowTimes::tombstone($table, $id, $at);
    }

    private static function insertLine(string $table, int $id, string $operation, ?string $payload, ?array $columns, string $at): void
    {
        DB::table('sync_outbox')->insert([ // sync: recorded (the outbox itself)
            'table_name' => $table,
            'record_id' => $id,
            'operation' => $operation,
            'payload' => $payload,
            'changed_columns' => $columns === null ? null : json_encode(array_values($columns)),
            'changed_at' => $at,
            'group_id' => SyncGroup::current(),
            // The picture file goes along only when the row is new (or its file changed).
            'has_file' => $table === 'capture_evidence' && $operation === 'upsert' && in_array('file_path', $columns ?? ['file_path'], true),
            'attempts' => 0,
            'created_at' => now(),
        ]);
    }
}
