<?php

namespace App\Support\Sync;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two-way sync: rows created on the online hub must get ids from
 * `sync.id_offset` up, so they never meet the factory's ids (1, 2, 3 …).
 * MySQL keeps one AUTO_INCREMENT counter per table; this moves it.
 */
class IdOffset
{
    /** Synced tables whose next id is still below the offset. */
    public static function tablesBelow(): array
    {
        $offset = (int) config('sync.id_offset');
        $below = [];
        foreach (self::syncedTables() as $table) {
            if (self::nextId($table) < $offset) {
                $below[] = $table;
            }
        }

        return $below;
    }

    /** Move every synced table's counter up to the offset (never down). */
    public static function apply(): array
    {
        $offset = (int) config('sync.id_offset');
        $moved = [];
        foreach (self::tablesBelow() as $table) {
            DB::statement("ALTER TABLE `{$table}` AUTO_INCREMENT = {$offset}"); // sync: recorded (counter only, no rows change)
            $moved[] = $table;
        }

        return $moved;
    }

    private static function syncedTables(): array
    {
        $tables = array_map(
            fn ($row) => $row->t,
            DB::select("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = ? AND table_type = 'BASE TABLE'", [DB::getDatabaseName()]),
        );

        return array_values(array_filter($tables, fn ($t) => SyncOutbox::isSynced($t) && Schema::hasColumn($t, 'id')));
    }

    private static function nextId(string $table): int
    {
        // information_schema can be cached by MySQL 8; MAX(id) + 1 is the floor anyway.
        $auto = (int) (DB::selectOne('SELECT AUTO_INCREMENT AS a FROM information_schema.tables WHERE table_schema = ? AND table_name = ?', [DB::getDatabaseName(), $table])->a ?? 0);

        return max($auto, (int) DB::table($table)->max('id') + 1);
    }
}
