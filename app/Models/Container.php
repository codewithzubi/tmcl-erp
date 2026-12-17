<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Container extends Model
{
    // 15 Dec 2026 — `status` holds only a status set by hand (NULL = it
    // follows the meat on its own, see effectiveStatus()).
    public const STATUSES = ['Pending', 'Processing', 'Exported'];

    protected $fillable = ['name', 'vendor', 'container_date', 'serial', 'planned_weight', 'status', 'closed_at'];

    protected $casts = [
        'container_date' => 'date:Y-m-d',
        'serial' => 'integer',
        'planned_weight' => 'decimal:2',
        'closed_at' => 'datetime',
    ];

    public function meatTransferEntries()
    {
        return $this->hasMany(MeatTransferEntry::class);
    }

    public function exportEntries()
    {
        return $this->hasMany(ExportEntry::class);
    }

    /** Nothing in it yet → Pending; meat in it → Processing; all of it gone out → Exported. */
    public static function autoStatus(float $input, float $exported): string
    {
        if ($input <= 0.01) {
            return 'Pending';
        }

        return $input - $exported <= 0.01 ? 'Exported' : 'Processing';
    }

    public function effectiveStatus(): string
    {
        if ($this->status) {
            return $this->status;
        }
        $auto = self::autoStatus(
            (float) $this->meatTransferEntries()->sum('quantity'),
            (float) $this->exportEntries()->sum('export_quantity'),
        );
        // 15 Dec 2026 — all cartons made from it have been shipped → Exported.
        $cartons = BonelessCarton::whereIn('boneless_batch_id', BonelessBatch::where('container_id', $this->id)->select('id'));
        $total = (clone $cartons)->count();
        if ($auto === 'Processing' && $total > 0 && (clone $cartons)->where('location', 'Exported')->count() === $total) {
            return 'Exported';
        }

        return $auto;
    }
}
