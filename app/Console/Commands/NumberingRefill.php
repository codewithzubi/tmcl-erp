<?php

namespace App\Console\Commands;

use App\Support\Numbering;
use App\Support\NumberSeries;
use App\Support\Sync\SyncRole;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Factory Local Server (two-way sync): keeps enough business numbers in
 * hand to work offline. Every series is topped up to `sync.reserve_packets`
 * packets in one call to the hub. A failed call is retried next minute;
 * the numbers still in hand keep working meanwhile.
 */
class NumberingRefill extends Command
{
    protected $signature = 'numbering:refill';

    protected $description = 'Fetch number packets from the online server when the reserve runs low';

    public function handle(): int
    {
        if (! SyncRole::isFactory()) {
            $this->info('Not a factory Local Server — nothing to do.');

            return self::SUCCESS;
        }

        $want = (int) config('sync.reserve_packets');
        $requests = [];
        foreach (NumberSeries::keys() as $series) {
            $packet = NumberSeries::packetSize($series);
            $left = Numbering::reserveLeft($series);
            if ($left < $packet * $want) {
                $requests[] = ['series' => $series, 'size' => $packet * $want - $left];
            }
        }
        if ($requests === []) {
            $this->info('Reserve full.');

            return self::SUCCESS;
        }

        try {
            $response = Http::withHeaders(['X-Sync-Key' => (string) config('sync.key')])
                ->acceptJson()->timeout(60)
                ->post(rtrim((string) config('sync.target_url'), '/').'/sync/blocks', ['requests' => $requests]);
        } catch (Throwable $e) {
            $this->warn('Could not reach the online server: '.$e->getMessage());

            return self::SUCCESS;
        }
        if (! $response->successful()) {
            $this->warn('Online server refused the packet request: '.$response->status().' '.mb_substr($response->body(), 0, 200));

            return self::SUCCESS;
        }

        $known = array_flip(NumberSeries::keys());
        foreach ((array) $response->json('blocks') as $block) {
            $series = (string) ($block['series'] ?? '');
            $start = (int) ($block['start'] ?? 0);
            $end = (int) ($block['end'] ?? 0);
            if (isset($known[$series]) && $start > 0 && $end >= $start) {
                Numbering::addReserve($series, $start, $end);
                $this->info("{$series}: {$start}–{$end}");
            }
        }

        return self::SUCCESS;
    }
}
