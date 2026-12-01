<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One small value that changes whenever data changes on this server.
 * Open app screens ask for it every few seconds (GET /api/data-version) and
 * reload their lists only when it differs from what they saw last — far
 * fewer requests than reloading every list on a timer.
 */
class DataVersion
{
    private const KEY = 'data_version';

    public static function bump(): void
    {
        try {
            Cache::forever(self::KEY, bin2hex(random_bytes(8)));
        } catch (Throwable) {
            // Never fail a save over this: screens still reload on focus/poll fallback.
        }
    }

    public static function current(): string
    {
        try {
            return (string) (Cache::get(self::KEY) ?? 'start');
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
