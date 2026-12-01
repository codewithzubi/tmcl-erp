<?php

namespace App\Support\Sync;

use Illuminate\Support\Facades\DB;

/**
 * Business rules checked again when the other side's changes arrive. Each
 * side checked them against its own data only; together they can still be
 * broken. Both changes are kept and the admin is told (Event Log, "Sync").
 */
class SyncRules
{
    public static function afterGroup(array $lines): void
    {
        $cartons = [];
        foreach ($lines as $line) {
            // only when this line set the carton (a new dispatch, or its carton changed)
            if ($line['table_name'] === 'dispatches' && $line['operation'] === 'upsert'
                && ! empty($line['payload']['carton_id'])
                && in_array('carton_id', $line['changed_columns'] ?? ['carton_id'], true)) {
                $cartons[] = (int) $line['payload']['carton_id'];
            }
        }

        foreach (array_unique($cartons) as $cartonId) {
            $dispatches = DB::table('dispatches')->where('carton_id', $cartonId)->pluck('dispatch_number')->all();
            if (count($dispatches) > 1) {
                $carton = DB::table('cartons')->where('id', $cartonId)->value('carton_number') ?? "#{$cartonId}";
                SyncConflicts::rule((string) $cartonId, sprintf(
                    'Carton %s is in %d dispatches (%s): it was dispatched on the factory and online at the same time. Please correct one of them.',
                    $carton, count($dispatches), implode(', ', $dispatches),
                ));
            }
        }
    }
}
