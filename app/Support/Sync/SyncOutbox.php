<?php

namespace App\Support\Sync;

use Illuminate\Support\Facades\DB;

/**
 * Writes one outbox line per changed row. Called inside the same DB
 * transaction as the save, so a rolled-back save leaves no line.
 * Does nothing unless this server is the sync source.
 */
class SyncOutbox
{
    public static function isSynced(string $table): bool
    {
        return ! in_array($table, config('sync.never_synced', []), true);
    }

    /** One upsert line per id with the row as stored now; a missing row becomes a delete line. */
    public static function recordRows(string $table, array $ids): void
    {
        if (! SyncRole::isSource() || ! self::isSynced($table)) {
            return;
        }

        foreach (array_unique($ids) as $id) {
            $row = DB::table($table)->where('id', $id)->first();
            if ($row === null) {
                self::insertLine($table, (int) $id, 'delete', null);

                continue;
            }
            $payload = json_encode((array) $row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            self::insertLine($table, (int) $id, 'upsert', $payload);
        }
    }

    public static function recordDelete(string $table, int $id): void
    {
        if (! SyncRole::isSource() || ! self::isSynced($table)) {
            return;
        }
        self::insertLine($table, $id, 'delete', null);
    }

    private static function insertLine(string $table, int $id, string $operation, ?string $payload): void
    {
        DB::table('sync_outbox')->insert([ // sync: recorded (the outbox itself)
            'table_name' => $table,
            'record_id' => $id,
            'operation' => $operation,
            'payload' => $payload,
            'has_file' => $table === 'capture_evidence',
            'attempts' => 0,
            'created_at' => now(),
        ]);
    }
}
