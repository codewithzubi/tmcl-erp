<?php

namespace App\Support\Sync;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Two-way sync keeps the two sides' row ids apart: the factory uses
 * 1 … id_offset - 1, the online hub id_offset and up.
 *
 * The hub gets this from MySQL itself (sync:hub-setup moves its counters up;
 * factory rows arriving later have lower ids and never move them).
 * The factory cannot: once a web row (id 1,000,000,019) is written there,
 * MySQL moves that table's counter past it, and the factory's next own row
 * would take an online id. So on the factory every new row gets its id
 * from a register here, always in the factory range.
 */
class SyncIds
{
    /** "creating": give a new factory row an id from the factory range. */
    public static function creating(Model $model): void
    {
        if (! SyncRole::isFactory() || ! $model->getIncrementing() || $model->getKey() !== null
            || ! SyncOutbox::isSynced($model->getTable())) {
            return;
        }
        $model->setAttribute($model->getKeyName(), self::nextFactoryId($model->getTable()));
    }

    /** "created": a row in the wrong range would overwrite the other side's row later — refuse it. */
    public static function created(Model $model): void
    {
        if (! SyncOutbox::isSynced($model->getTable()) || ! is_numeric($model->getKey())) {
            return;
        }
        $id = (int) $model->getKey();
        $offset = (int) config('sync.id_offset');
        if (SyncRole::isHub() && $id < $offset) {
            throw new RuntimeException('Online server setup is not finished: run php artisan sync:hub-setup.');
        }
        if (SyncRole::isFactory() && $id >= $offset) {
            throw new RuntimeException('A new row on the Local Server got an online id — ask the developer.');
        }
    }

    /** Next free id of a table in the factory range (register row "id:<table>", locked). */
    public static function nextFactoryId(string $table): int
    {
        $offset = (int) config('sync.id_offset');

        return DB::transaction(function () use ($table, $offset) {
            $key = 'id:'.$table;
            $row = DB::table('number_series')->where('series', $key)->lockForUpdate()->first();
            if (! $row) {
                $start = (int) DB::table($table)->where('id', '<', $offset)->max('id') + 1;
                DB::table('number_series')->insertOrIgnore([ // sync: recorded (never synced)
                    'series' => $key, 'next_value' => $start, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $row = DB::table('number_series')->where('series', $key)->lockForUpdate()->first();
            }
            $id = (int) $row->next_value;
            while (DB::table($table)->where('id', $id)->exists()) { // a row already there (e.g. inserted by hand)
                $id++;
            }
            if ($id >= $offset) {
                throw new RuntimeException("No more Local Server ids left for {$table}.");
            }
            DB::table('number_series')->where('id', $row->id)->update(['next_value' => $id + 1, 'updated_at' => now()]); // sync: recorded (never synced)

            return $id;
        });
    }
}
