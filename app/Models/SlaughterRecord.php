<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SlaughterRecord extends Model
{
    protected $fillable = [
        'animal_code', 'lot_id', 'sales_order_number', 'animal_sequence_number',
        'slaughter_date', 'start_datetime', 'slaughter_operator', 'processing_status', 'remarks',
        'supplier_id', 'supplier_ids', 'customer_id', 'customer_ids', 'agent', 'doctor', 'meat_checker', 'destination',
        'final_product', 'planned_chiller', 'belt_attachment', 'carcass_type',
        'teeth', 'age', 'gender', 'specie', 'breed', 'attachment_path', 'attachment_type', 'attachment_data',
        'attachment_title', 'attachment_description',
        'end_slaughter_at', 'reopened_at', 'reopened_by', 'rejection_weight', 'final_weight', 'custom_adjustments', 'rejected_pieces_entries',
        'offal_entries', 'supplier_rejection_recoveries', 'supplier_carcass_targets',
        'rejected_piece_ids', 're_weight_entries', 'chiller_transfers', 'blast_freezer_transfers',
        'chiller_transfer_qty', 'blast_freezer_transfer_qty', 'boti_transfer_qty', 'boneless_transfer_qty',
    ];

    protected $casts = [
        'slaughter_date' => 'date',
        'start_datetime' => 'datetime',
        'end_slaughter_at' => 'datetime',
        'reopened_at' => 'datetime',
        'custom_adjustments' => 'array',
        'rejected_pieces_entries' => 'array',
        'offal_entries' => 'array',
        'supplier_rejection_recoveries' => 'array',
        'rejected_piece_ids' => 'array',
        're_weight_entries' => 'array',
        'chiller_transfers' => 'array',
        'blast_freezer_transfers' => 'array',
        'customer_ids' => 'array',
        'supplier_ids' => 'array',
        'supplier_carcass_targets' => 'array',
    ];

    public function lot()
    {
        return $this->belongsTo(Lot::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function offalRecoveries()
    {
        return $this->hasMany(OffalRecovery::class);
    }

    public function carcassWeightRecords()
    {
        return $this->hasMany(CarcassWeightRecord::class);
    }

    public function veterinaryInspections()
    {
        return $this->hasMany(VeterinaryInspection::class);
    }

    public function meatDeductions()
    {
        return $this->hasMany(MeatDeduction::class);
    }

    public function bonelessRecord()
    {
        return $this->hasOne(BonelessProcessingRecord::class);
    }

    public function botiRecord()
    {
        return $this->hasOne(BotiProcessingRecord::class);
    }
}
