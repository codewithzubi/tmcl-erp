<?php

namespace App\Console\Commands;

use App\Support\Sync\IdOffset;
use App\Support\Sync\SyncRole;
use Illuminate\Console\Command;

/**
 * Online hub, once after `migrate` (and again after any migration that adds
 * a table): moves every synced table's id counter to `sync.id_offset`, so
 * web rows never take an id the factory uses. Safe to run any time.
 */
class SyncHubSetup extends Command
{
    protected $signature = 'sync:hub-setup';

    protected $description = 'Online server: start new ids at the online range (run after migrate)';

    public function handle(): int
    {
        if (! SyncRole::isHub()) {
            $this->error('SYNC_ROLE is not hub — run this only on the online server.');

            return self::FAILURE;
        }

        $moved = IdOffset::apply();
        $this->info($moved === [] ? 'All tables already start at the online range.' : 'Moved: '.implode(', ', $moved));

        return self::SUCCESS;
    }
}
