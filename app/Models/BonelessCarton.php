<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class BonelessCarton extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'boneless_batch_id', 'serial', 'carton_code', 'cut_type', 'gross_weight', 'tare_weight', 'net_weight',
        'weight_source', 'scale_id', 'weighed_at', 'weighed_by', 'locked', 'locked_at', 'locked_by', 'weight_history',
        'location', 'storage_name', 'location_at', 'carton_shipment_id',
    ];

    protected $casts = [
        'serial' => 'integer',
        'gross_weight' => 'decimal:2',
        'tare_weight' => 'decimal:2',
        'net_weight' => 'decimal:2',
        'weighed_at' => 'datetime',
        'locked' => 'boolean',
        'locked_at' => 'datetime',
        'weight_history' => 'array',
        'location_at' => 'datetime',
    ];

    /** Where a carton can be (15 Dec 2026, Further Processing PDF). */
    public const LOCATIONS = ['Boneless', 'Blast Freezer', 'Freezer', 'Chiller', 'Loading', 'Exported'];

    /** Places a carton can be sent to by hand (Exported only through a shipment). */
    public const MOVE_TARGETS = ['Blast Freezer', 'Freezer', 'Chiller', 'Loading'];

    public function batch()
    {
        return $this->belongsTo(BonelessBatch::class, 'boneless_batch_id');
    }
}
