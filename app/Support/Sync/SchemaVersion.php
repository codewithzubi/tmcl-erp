<?php

namespace App\Support\Sync;

use Illuminate\Support\Facades\DB;

class SchemaVersion
{
    /** Name of the newest migration that ran — both servers must match. */
    public static function current(): string
    {
        return (string) DB::table('migrations')->max('migration');
    }
}
