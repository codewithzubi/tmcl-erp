<?php

namespace App\Support;

use App\Http\Controllers\CarcassWeightRecordController;
use App\Models\CarcassWeightRecord;
use App\Models\SlaughterRecord;

/**
 * Dec 2026 plan step 2 — read-only check of all carcass weight data (every
 * Slaughter ID, ended ones too) for the problems found in the 3-9 Dec logs:
 * the same animal saved more than once, locked pieces with no weight, records
 * with no weight at all, ended slaughters with unlocked pieces, odd weights.
 * It changes nothing; fixing is done in the app (delete with reason, unlock).
 */
class CarcassDataCheck
{
    public const DUPLICATE = 'duplicate';

    public const LIGHT_LOCKED = 'light_locked';

    public const EMPTY_RECORD = 'empty_record';

    public const UNLOCKED_ENDED = 'unlocked_ended';

    public const ODD_WEIGHT = 'odd_weight';

    public const HOOK_NOT_TAKEN = 'hook_not_taken';

    public const TYPES = [
        self::DUPLICATE => 'Same animal saved more than once',
        self::LIGHT_LOCKED => 'Locked piece under 2 kg',
        self::EMPTY_RECORD => 'Record with no weight',
        self::UNLOCKED_ENDED => 'Ended slaughter with unlocked pieces',
        self::ODD_WEIGHT => 'Piece far from its other pieces',
        self::HOOK_NOT_TAKEN => 'Hook weight not taken off',
    ];

    /** @return array{types: array<string, string>, slaughters: int, records: int, problems: list<array<string, mixed>>} */
    public static function run(): array
    {
        $slaughters = SlaughterRecord::query()
            ->get(['id', 'animal_code', 'processing_status', 'slaughter_date'])
            ->keyBy('id');
        $records = CarcassWeightRecord::query()->orderBy('id')->get();
        $problems = [];

        foreach ($records->groupBy('slaughter_record_id') as $slaughterId => $list) {
            $slaughter = $slaughters[$slaughterId] ?? null;
            $ended = $slaughter?->processing_status === 'Completed';

            // Same animal number more than once on one Slaughter ID.
            foreach ($list->groupBy(fn (CarcassWeightRecord $r) => CarcassWeightRecord::serialOf($r->carcass_animal_id)) as $serial => $same) {
                if ($serial === '' || $same->count() < 2) {
                    continue;
                }
                $keep = self::bestOf($same);
                foreach ($same as $r) {
                    $isKeep = $r->id === $keep->id;
                    $problems[] = self::row(self::DUPLICATE, $slaughter, $r,
                        ($isKeep ? 'Suggested to KEEP' : 'Suggested to DELETE')
                        .' — animal '.$serial.' has '.$same->count().' records; this one has '
                        .count($r->lockedPieceCodes()).' locked piece(s), '.self::kg(self::total($r)).' kg.',
                        ['group' => $slaughterId.'/'.$serial, 'suggest' => $isKeep ? 'keep' : 'delete']);
                }
            }

            foreach ($list as $r) {
                $pieces = self::pieces($r);
                $locked = $r->lockedPieceCodes();
                $weights = [];
                foreach ($pieces as $code) {
                    $weights[$code] = (float) $r->{CarcassWeightRecord::PIECE_COLUMNS[$code]};
                }

                if (array_sum($weights) <= 0) {
                    $problems[] = self::row(self::EMPTY_RECORD, $slaughter, $r,
                        'No piece has any weight'.($locked ? ' (but '.implode(', ', $locked).' locked)' : '').'.');
                } else {
                    foreach ($weights as $code => $w) {
                        if (in_array($code, $locked, true) && $w < CarcassWeightRecordController::MIN_LOCKED_PIECE_KG) {
                            $problems[] = self::row(self::LIGHT_LOCKED, $slaughter, $r,
                                sprintf('%s is locked at %.2f kg (only the hook was on the scale?).', $code, $w),
                                ['piece' => $code]);
                        }
                    }
                }

                $missing = array_values(array_diff($pieces, $locked));
                if ($ended && $missing && array_sum($weights) > 0) { // an empty one is listed above
                    $problems[] = self::row(self::UNLOCKED_ENDED, $slaughter, $r, implode(', ', $missing).' not locked.');
                }

                // Client list 8-12-2026 points 17/21 — weighed with Hook Weight 0
                // (or the hook changed only after the pieces were saved): the
                // saved weight still has the hook in it.
                if (self::hookNotTakenOff($r)) {
                    $n = count(self::weighedPieces($r));
                    $problems[] = self::row(self::HOOK_NOT_TAKEN, $slaughter, $r, sprintf(
                        'Saved with the hook still in the weight (Hook Weight on record: %s kg; total %.2f kg = the scale readings). %d piece(s) — each needs the hook taken off.',
                        self::kg((float) $r->hook_weight), self::total($r), $n,
                    ), ['pieces' => $n]);
                }

                $weighed = array_filter($weights, fn (float $w) => $w > 0);
                if (count($weighed) >= 2) {
                    foreach ($weighed as $code => $w) {
                        $others = array_diff_key($weighed, [$code => true]);
                        $avg = array_sum($others) / count($others);
                        if ($w < $avg * 0.5 || $w > $avg * 2) {
                            $problems[] = self::row(self::ODD_WEIGHT, $slaughter, $r,
                                sprintf('%s is %.2f kg — its other pieces average %.2f kg.', $code, $w, $avg), ['piece' => $code]);
                        }
                    }
                }
            }
        }

        $order = array_flip(array_keys(self::TYPES));
        usort($problems, fn (array $a, array $b) => [$order[$a['type']], $b['slaughter_record_id'], $a['serial_sort'], $a['record_id']]
            <=> [$order[$b['type']], $a['slaughter_record_id'], $b['serial_sort'], $b['record_id']]);

        return [
            'types' => self::TYPES,
            'slaughters' => $slaughters->count(),
            'records' => $records->count(),
            'problems' => array_map(function (array $p) {
                unset($p['serial_sort']);

                return $p;
            }, $problems),
        ];
    }

    /**
     * True when no hook was taken off this animal's weights: the saved total
     * equals the scale readings (hanging weight). A correctly saved animal has
     * hanging = total + one hook per piece.
     */
    public static function hookNotTakenOff(CarcassWeightRecord $r): bool
    {
        $total = self::total($r);

        return $total > 0 && abs((float) $r->hanging_weight - $total) < 0.05;
    }

    /** @return string[] codes of this animal's pieces that have a weight */
    public static function weighedPieces(CarcassWeightRecord $r): array
    {
        return array_values(array_filter(self::pieces($r),
            fn (string $code) => (float) $r->{CarcassWeightRecord::PIECE_COLUMNS[$code]} > 0));
    }

    /** The duplicate to keep: most locked pieces, then most weight, then the newest. */
    private static function bestOf($same): CarcassWeightRecord
    {
        return $same->sort(fn (CarcassWeightRecord $a, CarcassWeightRecord $b) => [count($b->lockedPieceCodes()), self::total($b), $b->id]
            <=> [count($a->lockedPieceCodes()), self::total($a), $a->id])->first();
    }

    private static function pieces(CarcassWeightRecord $r): array
    {
        return SlaughterCloseCheck::PIECES_BY_CUT[$r->cut_type ?: 'Quarter'] ?? SlaughterCloseCheck::PIECES_BY_CUT['Quarter'];
    }

    private static function total(CarcassWeightRecord $r): float
    {
        $sum = 0.0;
        foreach (self::pieces($r) as $code) {
            $sum += (float) $r->{CarcassWeightRecord::PIECE_COLUMNS[$code]};
        }

        return round($sum, 2);
    }

    private static function row(string $type, ?SlaughterRecord $slaughter, CarcassWeightRecord $r, string $detail, array $extra = []): array
    {
        $serial = CarcassWeightRecord::serialOf($r->carcass_animal_id);

        return array_merge([
            'type' => $type,
            'slaughter_record_id' => (int) $r->slaughter_record_id,
            'slaughter_code' => $slaughter?->animal_code,
            'slaughter_date' => $slaughter?->slaughter_date?->toDateString(),
            'slaughter_ended' => $slaughter?->processing_status === 'Completed',
            'record_id' => $r->id,
            'animal' => $r->carcass_animal_id,
            'serial' => $serial,
            'serial_sort' => str_pad($serial, 12, '0', STR_PAD_LEFT),
            'total_kg' => self::total($r),
            'saved_at' => $r->created_at?->toIso8601String(),
            'detail' => $detail,
            'group' => null,
            'suggest' => null,
            'piece' => null,
            'pieces' => null,
        ], $extra);
    }

    private static function kg(float $value): string
    {
        return number_format($value, 2);
    }
}
