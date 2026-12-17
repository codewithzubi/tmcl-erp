<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// 15 Dec 2026 — one move of one carton (from → to, when, who).
class CartonMovement extends Model
{
    protected $fillable = [
        'boneless_carton_id', 'boneless_batch_id', 'from_location', 'from_storage', 'to_location', 'to_storage',
        'moved_at', 'moved_by', 'carton_shipment_id', 'remarks',
    ];

    protected $casts = ['moved_at' => 'datetime'];
}
