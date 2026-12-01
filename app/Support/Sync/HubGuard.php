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
            if (! $model->exists) {
                throw new AccessDeniedHttpException(self::WEIGHT_ONLY_MESSAGE);
            }
            if ($model->isDirty(self::WEIGHT_COLUMNS)) {
                throw new AccessDeniedHttpException(self::WEIGHT_ONLY_MESSAGE);
            }
        }
    }

    public static function deleting(Model $model): void
    {
        if (SyncRole::isHub() && in_array($model->getTable(), self::DESKTOP_ONLY_TABLES, true)) {
            throw new AccessDeniedHttpException(self::WEIGHT_ONLY_MESSAGE);
        }
    }
}
