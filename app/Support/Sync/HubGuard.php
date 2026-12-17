<?php

namespace App\Support\Sync;

use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Online hub (two-way sync): web entry is open, except what only the
 * factory desktop app may do — weighing (scale weights, carcass pieces)
 * and camera photos. Rows that arrive from the factory are written without
 * model events, so this never stops the sync itself.
 */
class HubGuard
{
    public const WEIGHT_ONLY_MESSAGE = 'Weighing and camera photos are done only on the factory desktop app.';

    /** True only inside a signed weight correction (see allowCorrection). */
    private static bool $correcting = false;

    /**
     * 15 Dec 2026 — a weight correction typed by hand on the web (Edit on a
     * piece, Data Check hook fix): the person's own password, the "Edit
     * Locked Weight" permission and a reason are checked first, and it goes
     * to the Event Log. Only inside $work may an existing carcass record's
     * weights change on the hub; it reaches the factory through the normal
     * sync. Photos stay desktop-only.
     * 15 Dec 2026 — also an empty animal added by hand to an old session on
     * the web (signed the same way); its pieces are then written with Edit.
     */
    public static function allowCorrection(callable $work): mixed
    {
        $before = self::$correcting;
        self::$correcting = true;
        try {
            return $work();
        } finally {
            self::$correcting = $before;
        }
    }

    /** Tables the web never writes. */
    private const DESKTOP_ONLY_TABLES = ['carcass_weight_pieces', 'capture_evidence'];

    /** Carcass weight fields that come only from the scale. */
    public const WEIGHT_COLUMNS = [
        'measured_weight', 'hanging_weight', 'weight_date_time', 'scale_id', 'final_carcass_weight',
        'rejected_weight', 'hook_weight', 'total_gross_weight', 'live_weight',
        'left_hind_quarter', 'right_hind_quarter', 'left_fore_quarter', 'right_fore_quarter',
        'piece_weight_locks',
    ];

    public static function saving(Model $model): void
    {
        if (! SyncRole::isHub()) {
            return;
        }
        $table = $model->getTable();
        if (in_array($table, self::DESKTOP_ONLY_TABLES, true)) {
            throw new AccessDeniedHttpException(self::WEIGHT_ONLY_MESSAGE);
        }
        if ($table === 'carcass_weight_records') {
            if (! $model->exists && ! self::$correcting) {
                throw new AccessDeniedHttpException(self::WEIGHT_ONLY_MESSAGE);
            }
            if (! self::$correcting && self::weightChanged($model)) {
                throw new AccessDeniedHttpException(self::WEIGHT_ONLY_MESSAGE);
            }
        }
    }

    /**
     * 15 Dec 2026 — a real weight change only: the web sends 43 back for a
     * stored "43.00" (same number, other spelling), which is not a change.
     */
    private static function weightChanged(Model $model): bool
    {
        foreach (array_keys(array_intersect_key($model->getDirty(), array_flip(self::WEIGHT_COLUMNS))) as $column) {
            $old = $model->getOriginal($column);
            $new = $model->getAttributes()[$column] ?? null;
            if (is_numeric($old) && is_numeric($new) && abs((float) $old - (float) $new) < 0.000001) {
                continue;
            }
            $oldJson = is_string($old) ? json_decode($old, true) : $old;
            $newJson = is_string($new) ? json_decode($new, true) : $new;
            if (is_array($oldJson) && is_array($newJson)) {
                ksort($oldJson);
                ksort($newJson);
                if ($oldJson == $newJson) {
                    continue;
                }
            }
            if ($old !== null && $new !== null && ! is_numeric($old) && strtotime((string) $old) !== false
                && strtotime((string) $old) === strtotime((string) $new)) {
                continue;
            }

            return true;
        }

        return false;
    }

    public static function deleting(Model $model): void
    {
        if (SyncRole::isHub() && in_array($model->getTable(), self::DESKTOP_ONLY_TABLES, true)) {
            throw new AccessDeniedHttpException(self::WEIGHT_ONLY_MESSAGE);
        }
    }
}
