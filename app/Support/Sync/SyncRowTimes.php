<?php

namespace App\Support\Sync;

use Illuminate\Support\Facades\DB;

/**
 * When each field of a synced row last changed on this server (from a save
 * here, or from a line of the other side that won), and which rows were
 * deleted here. Tables `sync_row_times` and `sync_tombstones`, never synced.
 */
class SyncRowTimes
{
    /** @return array<string, string> field => time */
    public static function get(string $table, int $id): array
    {
        $json = DB::table('sync_row_times')->where('table_name', $table)->where('record_id', $id)->value('times');

        return $json ? (array) json_decode($json, true) : [];
    }

    /** Set these fields' time (keeps the other fields' times). */
    public static function touch(string $table, int $id, array $columns, string $at): void
    {
        if ($columns === []) {
            return;
        }
        $times = array_replace(self::get($table, $id), array_fill_keys($columns, $at));
        DB::table('sync_row_times')->upsert( // sync: recorded (never synced)
            [['table_name' => $table, 'record_id' => $id, 'times' => json_encode($times)]],
            ['table_name', 'record_id'],
            ['times'],
        );
    }

    public static function tombstone(string $table, int $id, string $at): void
    {
        DB::table('sync_tombstones')->upsert( // sync: recorded (never synced)
            [['table_name' => $table, 'record_id' => $id, 'deleted_at' => $at]],
            ['table_name', 'record_id'],
            ['deleted_at'],
        );
        DB::table('sync_row_times')->where('table_name', $table)->where('record_id', $id)->delete(); // sync: recorded (never synced)
    }

    public static function isDeleted(string $table, int $id): bool
    {
        return DB::table('sync_tombstones')->where('table_name', $table)->where('record_id', $id)->exists();
    }

    /** Drop tombstones and times older than the sync retention. */
    public static function prune(): void
    {
        DB::table('sync_tombstones')
            ->where('deleted_at', '<', now('UTC')->subDays((int) config('sync.retention_days')))
            ->delete(); // sync: recorded (never synced)
    }
}
