<?php

namespace App\Support\Sync;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * "The later change wins" compares the two servers' clocks, so they must
 * agree. Every push and pull answer carries the other server's time; the
 * difference is kept and shown in Server Settings when it is too large.
 */
class SyncClockCheck
{
    public static function record(mixed $serverTime): void
    {
        if (! SyncRole::pushes() || ! is_string($serverTime) || $serverTime === '') {
            return;
        }
        try {
            $skew = (int) round(Carbon::parse($serverTime)->diffInSeconds(now('UTC'), false));
        } catch (Throwable) {
            return;
        }
        SyncState::set('clock_skew_seconds', (string) $skew);
    }

    /** Warning text, or null when the clocks agree well enough. */
    public static function warning(): ?string
    {
        $skew = SyncState::get('clock_skew_seconds');
        if ($skew === null || abs((int) $skew) <= (int) config('sync.max_clock_skew')) {
            return null;
        }

        return sprintf('This server\'s clock differs from the online server by %d seconds — set the Windows time to update automatically.', abs((int) $skew));
    }
}
