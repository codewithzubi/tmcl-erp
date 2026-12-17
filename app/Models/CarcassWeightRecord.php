<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CarcassWeightRecord extends Model
{
    /** Name of the scope that hides deleted animals (see booted()). */
    public const NOT_DELETED = 'not_deleted';

    /**
     * Piece code -> the weight column it is stored in. Same as the apps'
     * pieceFieldFor(): Dual's FQ/HQ and Full Carcass's FC use the left side.
     */
    public const PIECE_COLUMNS = [
        'FQ1' => 'right_fore_quarter',
        'FQ2' => 'left_fore_quarter',
        'HQ1' => 'right_hind_quarter',
        'HQ2' => 'left_hind_quarter',
        'FQ' => 'left_fore_quarter',
        'HQ' => 'left_hind_quarter',
        'FC' => 'left_fore_quarter',
    ];

    protected $fillable = [
        'client_uuid',
        'slaughter_record_id', 'carcass_animal_id', 'hanging_weight', 'weight_date_time', 'scale_id',
        'left_hind_quarter', 'right_hind_quarter', 'left_fore_quarter', 'right_fore_quarter',
        'manual_override', 'supervisor_approval', 'final_carcass_weight',
        'gender', 'specie', 'breed', 'age', 'teeth', 'reference_no', 'comments', 'hook_weight', 'photo_path', 'locked', 'photo_locked',
        'customer_id', 'supplier_id', 'chiller_name', 'blast_freezer_name', 'print_tags', 'cut_type',
        'piece_customers', 'piece_suppliers', 'piece_chillers', 'piece_chiller_in_times', 'piece_blast_freezers',
        'piece_blast_freezer_in_times', 'piece_freezers', 'piece_freezer_in_times', 'piece_photos',
        'piece_weight_locks', 'piece_hook_weights', 'in_progress',
    ];

    protected $casts = [
        'weight_date_time' => 'datetime',
        'deleted_at' => 'datetime',
        'version' => 'integer',
        'manual_override' => 'boolean',
        'locked' => 'boolean',
        'photo_locked' => 'boolean',
        'in_progress' => 'boolean',
        'piece_customers' => 'array',
        'piece_suppliers' => 'array',
        'piece_chillers' => 'array',
        'piece_chiller_in_times' => 'array',
        'piece_weight_locks' => 'array',
        'piece_hook_weights' => 'array',
        // Point 8 — set only by the reject / minus / undo actions, never by a save.
        'piece_rejections' => 'array',
        // Points 12-13 — set only at End Slaughter (re-weighed piece sold to
        // another customer / commercial agent), never by an ordinary save.
        'piece_sales' => 'array',
        'piece_blast_freezers' => 'array',
        'piece_blast_freezer_in_times' => 'array',
        'piece_freezers' => 'array',
        'piece_freezer_in_times' => 'array',
        'piece_photos' => 'array',
    ];

    // A deleted animal stays in the table (deleted_at set) but is left out of
    // every list, report and count. Use withoutGlobalScope(NOT_DELETED) to see it.
    protected static function booted(): void
    {
        static::addGlobalScope(self::NOT_DELETED, function (Builder $query) {
            $query->whereNull($query->getModel()->getTable().'.deleted_at');
        });

        // Dec 2026 step 7 — any change made through the app (save, lock,
        // unlock, approve, delete, restore, transfer) adds 1 to the version.
        // Lines applied by sync are written straight to the table, so the
        // number they bring from the other server is kept as it is.
        static::saving(function (self $record) {
            if ($record->exists && $record->isDirty() && ! $record->isDirty('version')) {
                $record->version = (int) ($record->getOriginal('version') ?? 1) + 1;
            }
        });
    }

    /** Serial number of the animal: the first part of its Animal ID ("61/Cow/..." -> "61"). */
    public static function serialOf(?string $animalId): string
    {
        return trim(explode('/', (string) $animalId)[0]);
    }

    /** Piece codes locked on this record (only those set to true). */
    public function lockedPieceCodes(): array
    {
        return array_keys(array_filter((array) ($this->piece_weight_locks ?? [])));
    }

    public function slaughterRecord()
    {
        return $this->belongsTo(SlaughterRecord::class);
    }
}
