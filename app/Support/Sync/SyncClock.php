<?php

namespace App\Support\Sync;

/**
 * Time of a change, as both servers compare it: UTC with microseconds, in
 * a fixed text form so two times compare correctly as strings.
 */
class SyncClock
{
    public static function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }

    /** Text form of a value read back from a DATETIME(6) column. */
    public static function normalize(?string $time): ?string
    {
        if ($time === null || $time === '') {
            return null;
        }

        return str_contains($time, '.') ? str_pad($time, 26, '0') : $time.'.000000';
    }
}
