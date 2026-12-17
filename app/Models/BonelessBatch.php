<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

// 15 Dec 2026 — a Boneless ID (B-01 …): meat taken from a container and
// packed into cartons (BonelessCarton).
class BonelessBatch extends Model
{
    use SoftDeletes;

    /**
     * 15 Dec 2026 (PDF p.12 + client): every Further Processing department
     * makes IDs and cartons the same way, each on its own screen with its own
     * ID series. Only Boneless has a Cut Type.
     * group => [departments, number series, code prefix, [permission module, page], has cut type]
     */
    public const GROUPS = [
        'boneless' => ['departments' => ['Boneless Frozen', 'Boneless Cooked', 'Boneless Vacuum'], 'series' => 'boneless_batch',
            'prefix' => 'B-', 'permission' => ['boneless-processing', 'boneless-processing'], 'cut_type' => true],
        'boti' => ['departments' => ['Boti'], 'series' => 'boti_batch',
            'prefix' => 'BT-', 'permission' => ['boti-processing', 'boti-processing'], 'cut_type' => false],
        'map' => ['departments' => ['MAP'], 'series' => 'map_batch',
            'prefix' => 'MAP-', 'permission' => ['departments', 'map'], 'cut_type' => false],
        'vacuum-carcass' => ['departments' => ['Vacuum Carcass'], 'series' => 'vacuum_carcass_batch',
            'prefix' => 'VC-', 'permission' => ['departments', 'vacuum-carcass'], 'cut_type' => false],
        'frozen-carcass' => ['departments' => ['Frozen Carcass'], 'series' => 'frozen_carcass_batch',
            'prefix' => 'FC-', 'permission' => ['departments', 'frozen-carcass'], 'cut_type' => false],
    ];

    /** Meat Transfer departments whose meat is made into IDs and cartons. */
    public const DEPARTMENTS = ['Boneless Frozen', 'Boneless Cooked', 'Boneless Vacuum', 'Boti', 'MAP', 'Vacuum Carcass', 'Frozen Carcass'];

    /**
     * Meat Transfer departments whose container meat an ID of this group can take
     * (its own departments; Boneless also the older Boneless names).
     */
    public static function sourceDepartments(string $group): array
    {
        $own = self::GROUPS[$group]['departments'];

        return $group === 'boneless' ? array_merge($own, ['Boneless', 'Boneless for Frozen', 'Boneless for Carcass']) : $own;
    }

    public static function groupOf(string $department): string
    {
        foreach (self::GROUPS as $key => $g) {
            if (in_array($department, $g['departments'], true)) {
                return $key;
            }
        }

        return 'boneless';
    }

    public function group(): array
    {
        return self::GROUPS[self::groupOf((string) $this->department)];
    }

    protected $fillable = [
        'code', 'serial', 'department', 'boneless_date', 'customer_id', 'consignee', 'destination', 'product_name',
        'container_id', 'cut_type', 'slaughter_record_ids', 'slaughter_date', 'supplier_names', 'input_weight',
        'default_tare', 'tag_template', 'remarks', 'created_by',
    ];

    protected $casts = [
        'boneless_date' => 'date:Y-m-d',
        'slaughter_date' => 'date:Y-m-d',
        'slaughter_record_ids' => 'array',
        'serial' => 'integer',
        'input_weight' => 'decimal:2',
        'default_tare' => 'decimal:2',
    ];

    public function cartons()
    {
        return $this->hasMany(BonelessCarton::class)->orderBy('serial');
    }

    public function container()
    {
        return $this->belongsTo(Container::class);
    }
}
