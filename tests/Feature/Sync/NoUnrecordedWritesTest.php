<?php

namespace Tests\Feature\Sync;

use Tests\TestCase;

/**
 * Query-level writes skip Eloquent events, so the sync outbox never hears
 * about them. Each one must be marked "// sync: recorded" and followed by a
 * SyncOutbox::recordRows/recordDelete call. This test fails when a new
 * unmarked one appears.
 */
class NoUnrecordedWritesTest extends TestCase
{
    private const WRITE = '/\)->(update|delete|increment|decrement|insert|upsert|insertGetId|insertOrIgnore|updateOrInsert|truncate)\(|^\s*->(update|delete|increment|decrement|insert|upsert|insertOrIgnore|updateOrInsert|truncate)\(|DB::(statement|insert|update|delete|unprepared)\(|Quietly\(|withoutEvents/';

    private const IGNORE = '/Storage::disk\(|currentAccessToken\(\)->delete\(/';

    public function test_every_query_write_is_marked(): void
    {
        $unmarked = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) as $n => $line) {
                if (preg_match(self::WRITE, $line) && ! preg_match(self::IGNORE, $line)
                    && ! str_contains($line, '// sync: recorded')) {
                    $unmarked[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname()).':'.($n + 1);
                }
            }
        }
        sort($unmarked);

        $this->assertSame([], $unmarked, "Writes that skip model events must call SyncOutbox and end with '// sync: recorded':\n".implode("\n", $unmarked));
    }
}
