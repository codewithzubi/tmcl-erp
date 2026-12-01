<?php

namespace App\Support\Sync;

use Illuminate\Support\Str;

/**
 * Lines written during one save (one API request) share a group id, so the
 * other side applies them together or not at all — a Dispatch never
 * arrives with the carton changed but the storage session not.
 */
class SyncGroup
{
    private static ?string $current = null;

    public static function begin(): void
    {
        self::$current = (string) Str::uuid();
    }

    public static function end(): void
    {
        self::$current = null;
    }

    public static function current(): ?string
    {
        return self::$current;
    }
}
