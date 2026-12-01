<?php

namespace App\Console\Commands;

use App\Support\Sync\SchemaVersion;
use App\Support\Sync\SyncApplier;
use App\Support\DataVersion;
use App\Support\Sync\SyncClockCheck;
use App\Support\Sync\SyncRole;
use App\Support\Sync\SyncRowTimes;
use App\Support\Sync\SyncState;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Factory Local Server (two-way sync): fetches web changes from the online
 * hub and applies them here, in order. The cursor (last applied online
 * line) moves in the same transaction as the rows, so a line is applied
 * exactly once even if the run stops half way.
 */
class SyncPull extends Command
{
    protected $signature = 'sync:pull';

    protected $description = 'Fetch changes made on the online server and apply them on this Local Server';

    private const MAX_BATCHES_PER_RUN = 10;

    private const LOCK_SECONDS = 1800;

    private const TIME_BUDGET_SECONDS = 400;

    public function handle(): int
    {
        if (! SyncRole::isFactory()) {
            $this->info('SYNC_ROLE is not factory — nothing to do.');

            return self::SUCCESS;
        }

        $lock = Cache::lock('sync-pull', self::LOCK_SECONDS);
        if (! $lock->get()) {
            $this->info('Another pull is running');

            return self::SUCCESS;
        }

        try {
            $started = microtime(true);
            for ($i = 0; $i < self::MAX_BATCHES_PER_RUN && microtime(true) - $started < self::TIME_BUDGET_SECONDS; $i++) {
                if (! $this->pullOneBatch()) {
                    break;
                }
            }
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    /** @return bool true when lines were applied and more may follow */
    private function pullOneBatch(): bool
    {
        $after = (int) SyncState::get('pull_cursor', '0');
        try {
            $response = Http::withHeaders(['X-Sync-Key' => (string) config('sync.key')])
                ->acceptJson()
                ->timeout(120)
                ->post(rtrim((string) config('sync.target_url'), '/').'/sync/pull', [
                    'schema_version' => SchemaVersion::current(),
                    'after' => $after,
                ]);
        } catch (Throwable $e) {
            return $this->failed('Connection: '.$e->getMessage());
        }

        if (! $response->successful() || ! is_array($response->json('lines'))) {
            $message = $response->json('message') ?? mb_substr($response->body(), 0, 300);

            return $this->failed($response->status().': '.$message);
        }

        $lines = array_values(array_filter($response->json('lines'), fn ($l) => (int) ($l['id'] ?? 0) > $after));
        if ($lines === []) {
            $this->succeeded();

            return false;
        }

        [$files, $bad] = SyncApplier::check($lines);
        if ($bad !== null) {
            return $this->failed('line '.(int) $bad[0]['id'].': '.$bad[1]);
        }

        $parked = 0;
        try {
            DB::transaction(function () use ($lines, $files, &$parked) {
                // A save the database refuses is parked as a conflict; the rest goes on.
                $parked = SyncApplier::applyBatch($lines, $files, 'hub');
                SyncState::set('pull_cursor', (string) max(array_column($lines, 'id')));
                SyncRowTimes::prune();
            });
        } catch (Throwable $e) {
            return $this->failed('line '.(int) ($lines[0]['id'] ?? 0).': '.SyncApplier::safeMessage($e));
        }

        DataVersion::bump(); // web changes arrived: open screens on this server reload
        SyncClockCheck::record($response->json('server_time'));
        $this->succeeded();
        $this->info('Applied '.count($lines).' line(s)'.($parked > 0 ? ", {$parked} save(s) parked as conflicts" : '').'.');

        return (bool) $response->json('more');
    }

    private function failed(string $error): bool
    {
        $error = mb_substr($error, 0, 1000);
        SyncState::set('pull_last_error', $error);
        SyncState::set('pull_last_error_at', now()->toIso8601String());
        $this->warn('Pull stopped: '.$error);

        return false;
    }

    private function succeeded(): void
    {
        SyncState::set('pull_last_ok_at', now()->toIso8601String());
        SyncState::set('pull_last_error', null);
    }
}
