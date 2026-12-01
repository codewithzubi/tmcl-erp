<?php

namespace App\Console\Commands;

use App\Support\Sync\SyncApplier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Saves from the other side that could not be applied here (kept in
 * `sync_conflicts`). List them, try one again after the admin fixed the
 * cause, or mark one as handled.
 *
 *   php artisan sync:conflicts            list open conflicts
 *   php artisan sync:conflicts --retry=7  apply conflict 7 again
 *   php artisan sync:conflicts --resolve=7  mark conflict 7 as handled
 */
class SyncConflictsCommand extends Command
{
    protected $signature = 'sync:conflicts {--retry= : apply this conflict again} {--resolve= : mark this conflict as handled}';

    protected $description = 'List, retry or close sync conflicts';

    public function handle(): int
    {
        if ($id = $this->option('resolve')) {
            $n = DB::table('sync_conflicts')->where('id', (int) $id)->whereNull('resolved_at')
                ->update(['resolved_at' => now()]); // sync: recorded (never synced)
            $this->info($n ? "Conflict {$id} marked as handled." : "No open conflict {$id}.");

            return $n ? self::SUCCESS : self::FAILURE;
        }

        if ($id = $this->option('retry')) {
            $row = DB::table('sync_conflicts')->where('id', (int) $id)->whereNull('resolved_at')->first();
            if (! $row) {
                $this->error("No open conflict {$id}.");

                return self::FAILURE;
            }
            $lines = json_decode($row->lines, true);
            try {
                DB::transaction(function () use ($lines, $row, $id) {
                    foreach ($lines as $line) {
                        SyncApplier::applyLine($line, $row->origin);
                    }
                    DB::table('sync_conflicts')->where('id', (int) $id)->update(['resolved_at' => now()]); // sync: recorded (never synced)
                });
            } catch (Throwable $e) {
                $this->error('Still cannot apply: '.SyncApplier::safeMessage($e));

                return self::FAILURE;
            }
            $this->info("Conflict {$id} applied.");

            return self::SUCCESS;
        }

        $open = DB::table('sync_conflicts')->whereNull('resolved_at')->orderBy('id')->get();
        if ($open->isEmpty()) {
            $this->info('No open sync conflicts.');

            return self::SUCCESS;
        }
        $this->table(['Id', 'From', 'When', 'First change', 'Reason'], $open->map(function ($c) {
            $first = json_decode($c->lines, true)[0] ?? [];

            return [$c->id, $c->origin, $c->created_at, ($first['table_name'] ?? '?').' #'.($first['record_id'] ?? '?'), mb_substr($c->reason, 0, 80)];
        })->all());

        return self::SUCCESS;
    }
}
