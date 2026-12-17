<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

// 15 Dec 2026 — cartons loaded into a shipment (Loading), then dispatched (Exported).
class CartonShipment extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'code', 'serial', 'container_id', 'customer_id', 'consignee', 'destination', 'export_mode', 'export_reference',
        'mode_details', 'status', 'loaded_at', 'shipped_at', 'loaded_by', 'dispatched_by', 'carton_count', 'net_weight',
        'remarks', 'created_by',
    ];

    public const STATUSES = ['Loading', 'Exported'];

    protected $casts = [
        'serial' => 'integer',
        'mode_details' => 'array',
        'loaded_at' => 'datetime',
        'shipped_at' => 'datetime',
        'carton_count' => 'integer',
        'net_weight' => 'decimal:2',
    ];

    public function cartons()
    {
        return $this->hasMany(BonelessCarton::class)->orderBy('carton_code');
    }
}
