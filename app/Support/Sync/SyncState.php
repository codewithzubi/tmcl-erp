<?php

namespace App\Support\Sync;

use Illuminate\Support\Facades\DB;

/** Named values the sync keeps between runs (table `sync_state`, never synced). */
class SyncState
{
    public static function get(string $name, ?string $default = null): ?string
    {
        return DB::table('sync_state')->where('name', $name)->value('value') ?? $default;
    }

    public static function set(string $name, ?string $value): void
    {
        DB::table('sync_state')->updateOrInsert( // sync: recorded (never synced)
            ['name' => $name],
            ['value' => $value, 'updated_at' => now(), 'created_at' => now()],
        );
    }
}
