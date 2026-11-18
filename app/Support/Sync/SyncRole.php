<?php

namespace App\Support\Sync;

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
}
