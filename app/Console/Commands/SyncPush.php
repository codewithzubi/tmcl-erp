<?php

namespace App\Console\Commands;

use App\Models\SyncOutboxLine;
use App\Support\Sync\SchemaVersion;
use App\Support\Sync\SyncRole;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Factory Local Server → online: sends unsent outbox lines in id order.
 * A failing batch stops the run; nothing after it goes until it succeeds.
 * Errors are stored on the line (shown in Server Settings), never thrown.
 */
class SyncPush extends Command
{
    protected $signature = 'sync:push';

    protected $description = 'Send pending changes from the Local Server to the online server';

    private const MAX_BATCHES_PER_RUN = 10;

    // Lock outlives the run: no new batch starts after TIME_BUDGET, and one
    // batch is at most 120 s, so the lock (1800 s) never expires mid-run.
    private const LOCK_SECONDS = 1800;

    private const TIME_BUDGET_SECONDS = 400;

    public function handle(): int
    {
        if (! SyncRole::isSource()) {
            $this->info('SYNC_ROLE is not source — nothing to do.');

            return self::SUCCESS;
        }

        $lock = Cache::lock('sync-push', self::LOCK_SECONDS);
        if (! $lock->get()) {
            $this->info('Another push is running');

            return self::SUCCESS;
        }

        try {
            $started = microtime(true);
            for ($i = 0; $i < self::MAX_BATCHES_PER_RUN && microtime(true) - $started < self::TIME_BUDGET_SECONDS; $i++) {
                if (! $this->sendOneBatch()) {
                    break;
                }
            }
            $this->cleanup();
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    /** @return bool true when a batch went through and more may follow */
    private function sendOneBatch(): bool
    {
        $candidates = SyncOutboxLine::whereNull('sent_at')->orderBy('id')->limit((int) config('sync.batch_lines'))->get();
        if ($candidates->isEmpty()) {
            return false;
        }

        $maxBytes = (int) config('sync.batch_bytes');
        $bytes = 0;
        $lines = [];
        $missingFiles = [];
        foreach ($candidates as $line) {
            $entry = [
                'id' => $line->id,
                'table_name' => $line->table_name,
                'record_id' => $line->record_id,
                'operation' => $line->operation,
                'payload' => $line->payload === null ? null : json_decode($line->payload, true),
            ];
            $size = strlen((string) $line->payload);

            if ($line->has_file && $line->operation === 'upsert') {
                $path = (string) ($entry['payload']['file_path'] ?? '');
                $disk = Storage::disk('evidence');
                if ($path !== '' && $disk->exists($path)) {
                    $content = $disk->get($path);
                    $entry['file'] = ['path' => $path, 'base64' => base64_encode($content), 'sha256' => hash('sha256', $content)];
                    $size += (int) (strlen($content) * 4 / 3);
                } else {
                    $missingFiles[$line->id] = $path;
                }
            }

            if ($lines !== [] && $bytes + $size > $maxBytes) {
                unset($missingFiles[$line->id]);
                break;
            }
            $lines[] = $entry;
            $bytes += $size;
        }

        $first = $candidates->first();
        try {
            $response = Http::withHeaders(['X-Sync-Key' => (string) config('sync.key')])
                ->acceptJson()
                ->timeout(120)
                ->post(rtrim((string) config('sync.target_url'), '/').'/sync/receive', [
                    'schema_version' => SchemaVersion::current(),
                    'lines' => $lines,
                ]);
        } catch (Throwable $e) {
            $this->fail_($first, 'Connection: '.$e->getMessage());

            return false;
        }

        $appliedThrough = $response->json('applied_through');
        if (! $response->successful() || ! is_numeric($appliedThrough)) {
            $message = $response->json('message') ?? mb_substr($response->body(), 0, 300);
            $lineId = $response->json('line_id');
            $this->fail_($first, $response->status().': '.($lineId ? "line {$lineId}: " : '').$message);

            return false;
        }

        $sentIds = array_values(array_filter(array_column($lines, 'id'), fn ($id) => $id <= (int) $appliedThrough));
        SyncOutboxLine::whereIn('id', $sentIds)->update(['sent_at' => now(), 'last_error' => null]); // sync: recorded (outbox bookkeeping, never synced)
        foreach ($missingFiles as $id => $path) {
            SyncOutboxLine::where('id', $id)->update(['last_error' => "File missing on Local Server: {$path}"]); // sync: recorded (outbox bookkeeping, never synced)
        }
        $this->info('Sent '.count($sentIds).' line(s).');

        return count($sentIds) === count($lines);
    }

    private function fail_(SyncOutboxLine $line, string $error): void
    {
        $line->increment('attempts');
        $line->update(['last_error' => mb_substr($error, 0, 1000)]);
        $this->warn("Push stopped at line {$line->id}: {$error}");
    }

    private function cleanup(): void
    {
        SyncOutboxLine::whereNotNull('sent_at')
            ->where('sent_at', '<', now()->subDays((int) config('sync.retention_days')))
            ->delete(); // sync: recorded (outbox bookkeeping, never synced)
    }
}
