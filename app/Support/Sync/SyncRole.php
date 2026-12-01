<?php

namespace App\Support\Sync;

/**
 * off     = no sync (default)
 * source  = factory Local Server, one-way (sends to the online mirror)
 * mirror  = online, view-only (receives from the source)
 * factory = factory Local Server, two-way (sends, and fetches web changes)
 * hub     = online, two-way (receives from the factory, web writes allowed)
 */
class SyncRole
{
    public static function isSource(): bool
    {
        return config('sync.role') === 'source';
    }

    public static function isMirror(): bool
    {
        return config('sync.role') === 'mirror';
    }

    /** Two-way sync: the factory Local Server. */
    public static function isFactory(): bool
    {
        return config('sync.role') === 'factory';
    }

    /** Two-way sync: the online server. */
    public static function isHub(): bool
    {
        return config('sync.role') === 'hub';
    }

    /** Writes on this server are written to the outbox for the other side. */
    public static function recordsChanges(): bool
    {
        return self::isSource() || self::isFactory() || self::isHub();
    }

    /** This server sends its outbox (sync:push). */
    public static function pushes(): bool
    {
        return self::isSource() || self::isFactory();
    }

    /** This server takes pushed lines (/sync/receive). */
    public static function acceptsPush(): bool
    {
        return self::isMirror() || self::isHub();
    }
}
