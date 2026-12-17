<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

// 15 Dec 2026 — a carton tag layout for the label printer (sizes in mm).
class TagTemplate extends Model
{
    use SoftDeletes;

    protected $fillable = ['name', 'width_mm', 'height_mm', 'copies', 'elements', 'is_default', 'created_by'];

    protected $casts = [
        'width_mm' => 'decimal:1',
        'height_mm' => 'decimal:1',
        'copies' => 'integer',
        'elements' => 'array',
        'is_default' => 'boolean',
    ];
}
