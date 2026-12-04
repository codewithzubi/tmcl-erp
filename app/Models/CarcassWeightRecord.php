<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CarcassWeightRecord extends Model
{
    protected $fillable = [
        'slaughter_record_id', 'carcass_animal_id', 'hanging_weight', 'weight_date_time', 'scale_id',
        'left_hind_quarter', 'right_hind_quarter', 'left_fore_quarter', 'right_fore_quarter',
        'manual_override', 'supervisor_approval', 'final_carcass_weight',
        'gender', 'specie', 'breed', 'age', 'teeth', 'hook_weight', 'photo_path', 'locked', 'photo_locked',
        'customer_id', 'supplier_id', 'chiller_name', 'blast_freezer_name', 'print_tags', 'cut_type',
        'piece_customers', 'piece_suppliers', 'piece_chillers', 'piece_chiller_in_times', 'piece_blast_freezers',
        'piece_blast_freezer_in_times', 'piece_freezers', 'piece_freezer_in_times', 'piece_photos',
        'piece_weight_locks', 'in_progress',
    ];

    protected $casts = [
        'weight_date_time' => 'datetime',
        'manual_override' => 'boolean',
        'locked' => 'boolean',
        'photo_locked' => 'boolean',
        'in_progress' => 'boolean',
        'piece_customers' => 'array',
        'piece_suppliers' => 'array',
        'piece_chillers' => 'array',
        'piece_chiller_in_times' => 'array',
        'piece_weight_locks' => 'array',
        'piece_blast_freezers' => 'array',
        'piece_blast_freezer_in_times' => 'array',
        'piece_freezers' => 'array',
        'piece_freezer_in_times' => 'array',
        'piece_photos' => 'array',
    ];

    public function slaughterRecord()
    {
        return $this->belongsTo(SlaughterRecord::class);
    }
}
