<?php

namespace App\Support;

use App\Http\Controllers\CarcassWeightRecordController;
use App\Models\CarcassWeightRecord;
use App\Models\SlaughterRecord;

/**
 * Dec 2026 step 6 — the checklist run before a Slaughter ID is ended
 * (End Slaughter). "block" items must all pass; "warn" items are shown
 * but do not stop it. The app shows the same list the server checks.
 */
class SlaughterCloseCheck
{
    public const PIECES_BY_CUT = [
        'Quarter' => ['FQ1', 'FQ2', 'HQ1', 'HQ2'],
        'Dual' => ['FQ', 'HQ'],
        'Full Carcass' => ['FC'],
    ];

    /** A piece under half or over double its animal's other pieces' average. */
    private const ODD_LOW = 0.5;

    private const ODD_HIGH = 2.0;

    /** Problem lines shown per check; the rest are counted. */
    private const MAX_LINES = 40;

    /**
     * @return array{ok: bool, animals: int, checks: list<array{key: string, label: string, level: string, ok: bool, problems: list<string>}>}
     */
    public static function run(SlaughterRecord $slaughter): array
    {
        $records = CarcassWeightRecord::where('slaughter_record_id', $slaughter->id)->get()
            ->sortBy(fn (CarcassWeightRecord $r) => sprintf('%012s|%012d', CarcassWeightRecord::serialOf($r->carcass_animal_id), $r->id))
            ->values();

        $stillWeighing = [];
        $notLocked = [];
        $light = [];
        $notApproved = [];
        $odd = [];
        $bySerial = [];

        foreach ($records as $r) {
            $serial = CarcassWeightRecord::serialOf($r->carcass_animal_id);
            $name = 'Animal '.($serial !== '' ? $serial : '#'.$r->id);
            $bySerial[$serial !== '' ? $serial : '#'.$r->id][] = $r;

            if ($r->in_progress) {
                $stillWeighing[] = "{$name} is still open in a weighing session (not saved with Save).";
            }

            $pieces = self::PIECES_BY_CUT[$r->cut_type ?: 'Quarter'] ?? self::PIECES_BY_CUT['Quarter'];
            $locked = $r->lockedPieceCodes();
            $missing = array_values(array_diff($pieces, $locked));
            if ($missing) {
                $notLocked[] = "{$name}: ".implode(', ', $missing).' not locked.';
            }

            $weights = [];
            foreach ($pieces as $code) {
                $weights[$code] = (float) $r->{CarcassWeightRecord::PIECE_COLUMNS[$code]};
                if (in_array($code, $locked, true) && $weights[$code] < CarcassWeightRecordController::MIN_LOCKED_PIECE_KG) {
                    $light[] = sprintf('%s: %s is %.2f kg.', $name, $code, $weights[$code]);
                }
            }

            if (($r->supervisor_approval ?: 'Pending') !== 'Approved') {
                $notApproved[] = "{$name} is ".($r->supervisor_approval ?: 'Pending').'.';
            }

            $weighed = array_filter($weights, fn (float $w) => $w > 0);
            if (count($weighed) >= 2) {
                foreach ($weighed as $code => $w) {
                    $others = array_diff_key($weighed, [$code => true]);
                    $avg = array_sum($others) / count($others);
                    if ($avg > 0 && ($w < $avg * self::ODD_LOW || $w > $avg * self::ODD_HIGH)) {
                        $odd[] = sprintf('%s: %s is %.2f kg — its other pieces average %.2f kg.', $name, $code, $w, $avg);
                    }
                }
            }
        }

        $doubles = [];
        foreach ($bySerial as $serial => $list) {
            if (count($list) > 1) {
                $doubles[] = 'Animal '.$serial.' has '.count($list).' records (record no. '
                    .implode(', ', array_map(fn (CarcassWeightRecord $r) => $r->id, $list)).') — delete the wrong one.';
            }
        }

        $checks = [
            self::check('weighed', 'At least one animal weighed', 'block',
                $records->isEmpty() ? ['No animal has been weighed on this Slaughter ID.'] : []),
            self::check('finished', 'No weighing session still open', 'block', $stillWeighing),
            self::check('locked', 'Every piece of every animal locked', 'block', $notLocked),
            self::check('min_weight', 'No locked piece under '.self::kg(CarcassWeightRecordController::MIN_LOCKED_PIECE_KG).' kg', 'block', $light),
            self::check('duplicates', 'No animal number weighed twice', 'block', $doubles),
            self::check('approved', 'Every animal approved by the supervisor', 'block', $notApproved),
            self::check('odd_weight', 'No piece far lighter or heavier than its animal\'s other pieces', 'warn', $odd),
        ];

        return [
            'ok' => collect($checks)->every(fn (array $c) => $c['ok'] || $c['level'] !== 'block'),
            'animals' => $records->count(),
            'checks' => $checks,
        ];
    }

    /** The failed "block" items as message lines (for a refused End Slaughter). */
    public static function blockingLines(array $result): array
    {
        $lines = [];
        foreach ($result['checks'] as $c) {
            if ($c['level'] === 'block' && ! $c['ok']) {
                $lines[] = $c['label'].': '.implode(' ', array_slice($c['problems'], 0, 5))
                    .(count($c['problems']) > 5 ? ' …' : '');
            }
        }

        return $lines;
    }

    private static function check(string $key, string $label, string $level, array $problems): array
    {
        $more = count($problems) - self::MAX_LINES;
        $shown = array_slice($problems, 0, self::MAX_LINES);
        if ($more > 0) {
            $shown[] = "… and {$more} more.";
        }

        return ['key' => $key, 'label' => $label, 'level' => $level, 'ok' => $problems === [], 'problems' => $shown];
    }

    private static function kg(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }
}
