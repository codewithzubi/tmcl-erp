<?php

namespace App\Support;

use App\Support\Sync\SyncRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hands out business numbers (CUST-0007, SHP-0012, …) so that two servers
 * entering data at the same time can never give out the same number.
 *
 * - Today's servers (off / source / mirror) and the online hub: one register
 *   row per series (`number_series`), read and moved on under a row lock.
 * - Factory Local Server (two-way sync): numbers come from packets the hub
 *   granted in advance (`number_reserve`), so it keeps working offline.
 * - Numbers inside one parent (animals of one Lot): the side that created
 *   the parent counts from 1, the other side from `sync.scoped_split`.
 *
 * A number already on a row (typed by hand, or imported) is skipped.
 */
class Numbering
{
    /** Next number of a series, as an integer. */
    public static function next(string $series): int
    {
        return SyncRole::isFactory() ? self::fromReserve($series) : self::fromRegister($series);
    }

    /** Next number written out, e.g. "CUST-0007". */
    public static function code(string $series): string
    {
        return NumberSeries::format($series, self::next($series));
    }

    /**
     * Next number inside one parent row (e.g. animals of Lot 12).
     * $maxUsedIn(lo, hi) = highest number already used in that range, or 0.
     * $taken(n) = is n already used in this parent?
     */
    public static function scoped(string $series, int $parentId, callable $maxUsedIn, callable $taken): int
    {
        [$lo, $hi] = self::scopedRange($parentId);
        $key = "{$series}:{$parentId}:{$lo}";

        return DB::transaction(function () use ($key, $lo, $hi, $maxUsedIn, $taken) {
            $row = self::lockRegister($key, fn () => max($lo, $maxUsedIn($lo, $hi) + 1));
            $n = (int) $row->next_value;
            while ($taken($n)) {
                $n++;
            }
            if ($n > $hi) {
                throw ValidationException::withMessages(['number' => ['No numbers left for this lot.']]);
            }
            self::saveRegister($row->id, $n + 1);

            return $n;
        });
    }

    /** [lo, hi] this server may use inside a parent created by $parentId's side. */
    public static function scopedRange(int $parentId): array
    {
        if (! SyncRole::isFactory() && ! SyncRole::isHub()) {
            return [1, PHP_INT_MAX];
        }
        $parentIsOnline = $parentId >= (int) config('sync.id_offset');
        $ownParent = SyncRole::isHub() ? $parentIsOnline : ! $parentIsOnline;
        $split = (int) config('sync.scoped_split');

        return $ownParent ? [1, $split - 1] : [$split, PHP_INT_MAX];
    }

    /**
     * Hub: give the next free packet of a series to $holder (the factory).
     * The register moves past the packet, so the hub never uses those numbers.
     *
     * @return array{start:int,end:int}
     */
    public static function grant(string $series, int $size, string $holder): array
    {
        $size = max(1, $size);

        return DB::transaction(function () use ($series, $size, $holder) {
            $row = self::lockRegister($series, fn () => NumberSeries::maxUsed($series) + 1);
            // Numbers typed by hand above the register: start after them.
            $start = max((int) $row->next_value, NumberSeries::maxUsed($series) + 1);
            $end = $start + $size - 1;
            self::saveRegister($row->id, $end + 1);
            DB::table('number_block_grants')->insert([ // sync: recorded (never synced)
                'series' => $series, 'start_value' => $start, 'end_value' => $end,
                'holder' => $holder, 'granted_at' => now(),
            ]);

            return ['start' => $start, 'end' => $end];
        });
    }

    /** Factory: keep a packet the hub granted. */
    public static function addReserve(string $series, int $start, int $end): void
    {
        DB::table('number_reserve')->insert([ // sync: recorded (never synced)
            'series' => $series, 'start_value' => $start, 'end_value' => $end, 'next_value' => $start,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Factory: how many numbers of a series are still in hand. */
    public static function reserveLeft(string $series): int
    {
        return (int) DB::table('number_reserve')->where('series', $series)
            // end + 1 - next, never end - next: the columns are unsigned and a
            // used-up packet has next = end + 1.
            ->selectRaw('COALESCE(SUM(end_value + 1 - next_value), 0) AS n')->value('n');
    }

    private static function fromRegister(string $series): int
    {
        NumberSeries::get($series); // unknown series → error before touching anything

        return DB::transaction(function () use ($series) {
            $row = self::lockRegister($series, fn () => NumberSeries::maxUsed($series) + 1);
            $n = (int) $row->next_value;
            while (NumberSeries::taken($series, $n)) {
                $n++;
            }
            self::saveRegister($row->id, $n + 1);

            return $n;
        });
    }

    private static function fromReserve(string $series): int
    {
        NumberSeries::get($series);

        return DB::transaction(function () use ($series) {
            while (true) {
                $packet = DB::table('number_reserve')->where('series', $series)
                    ->whereColumn('next_value', '<=', 'end_value')
                    ->orderBy('id')->lockForUpdate()->first();
                if (! $packet) {
                    throw ValidationException::withMessages(['number' => [
                        'No '.str_replace('_', ' ', $series).' numbers left on this Local Server. '
                        .'They are fetched from the online server every minute — check the internet connection and try again.',
                    ]]);
                }
                $n = (int) $packet->next_value;
                while ($n <= $packet->end_value && NumberSeries::taken($series, $n)) {
                    $n++;
                }
                DB::table('number_reserve')->where('id', $packet->id)->update([ // sync: recorded (never synced)
                    'next_value' => min($n + 1, $packet->end_value + 1), 'updated_at' => now(),
                ]);
                if ($n <= $packet->end_value) {
                    return $n;
                }
            }
        });
    }

    private static function lockRegister(string $key, callable $initial): object
    {
        $row = DB::table('number_series')->where('series', $key)->lockForUpdate()->first();
        if ($row) {
            return $row;
        }
        DB::table('number_series')->insertOrIgnore([ // sync: recorded (never synced)
            'series' => $key, 'next_value' => $initial(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('number_series')->where('series', $key)->lockForUpdate()->first();
    }

    private static function saveRegister(int $id, int $next): void
    {
        DB::table('number_series')->where('id', $id)->update(['next_value' => $next, 'updated_at' => now()]); // sync: recorded (never synced)
    }
}
