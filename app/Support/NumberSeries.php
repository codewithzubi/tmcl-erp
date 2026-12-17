<?php

namespace App\Support;

use App\Models\BarnAllocation;
use App\Models\BonelessBatch;
use App\Models\BonelessProcessingRecord;
use App\Models\BotiProcessingRecord;
use App\Models\Carton;
use App\Models\Customer;
use App\Models\Dispatch;
use App\Models\Doctor;
use App\Models\GateEntry;
use App\Models\Grn;
use App\Models\LivestockInspection;
use App\Models\Lot;
use App\Models\MeatAllocation;
use App\Models\MeatChecker;
use App\Models\OffalRecovery;
use App\Models\Packet;
use App\Models\Proposal;
use App\Models\Requirement;
use App\Models\Shipment;
use App\Models\SlaughterRecord;
use App\Models\StorageSession;
use App\Models\StorageUnit;
use App\Models\Supplier;
use App\Models\SupplierSettlement;
use App\Models\VeterinaryInspection;
use InvalidArgumentException;

/**
 * Every business-number series: where its numbers live, how a number is
 * written, and the packet size the factory asks the hub for. The format of
 * every number stays exactly as it was ("CUST-0001", "BA-0001", …).
 */
class NumberSeries
{
    /** Storage unit code prefix per unit type (one series each). */
    public const STORAGE_UNIT_PREFIX = [
        'Chiller' => 'CH',
        'Blast Freezer' => 'BF',
        'Freezer' => 'FZ',
    ];

    /**
     * key => [model, column, prefix, pad, packet, where, also]
     * `also` = other columns written from the same number (checked too).
     */
    private static function table(): array
    {
        $plain = fn (string $model, string $column, string $prefix, int $packet, array $also = []) => [
            'model' => $model, 'column' => $column, 'prefix' => $prefix, 'pad' => 4,
            'packet' => $packet, 'where' => [], 'also' => $also,
        ];

        $series = [
            'customer' => $plain(Customer::class, 'customer_code', 'CUST-', 10),
            'supplier' => $plain(Supplier::class, 'supplier_code', 'SUP-', 10),
            'doctor' => $plain(Doctor::class, 'doctor_code', 'DOC-', 10),
            'meat_checker' => $plain(MeatChecker::class, 'meat_checker_code', 'MC-', 10),
            'gate_entry' => $plain(GateEntry::class, 'gate_entry_number', 'GATE-', 50),
            'grn' => $plain(Grn::class, 'grn_number', 'GRN-', 50),
            'barn_allocation' => $plain(BarnAllocation::class, 'allocation_number', 'BA-', 50, ['batch_number' => 'BATCH-']),
            'livestock_inspection' => $plain(LivestockInspection::class, 'inspection_number', 'LI-', 50),
            'veterinary_inspection' => $plain(VeterinaryInspection::class, 'inspection_number', 'VI-', 50),
            'boneless' => $plain(BonelessProcessingRecord::class, 'processing_number', 'BNL-', 50),
            // 15 Dec 2026 — Boneless ID: B-01, B-02 … (B-100 after B-99).
            'boneless_batch' => ['model' => BonelessBatch::class, 'column' => 'code', 'prefix' => 'B-', 'pad' => 2,
                'packet' => 20, 'where' => [['code', 'like', 'B-%']], 'also' => []],
            // 15 Dec 2026 — the other Further Processing screens: BT-01, MAP-01, VC-01, FC-01.
            'boti_batch' => ['model' => BonelessBatch::class, 'column' => 'code', 'prefix' => 'BT-', 'pad' => 2,
                'packet' => 20, 'where' => [['code', 'like', 'BT-%']], 'also' => []],
            'map_batch' => ['model' => BonelessBatch::class, 'column' => 'code', 'prefix' => 'MAP-', 'pad' => 2,
                'packet' => 20, 'where' => [['code', 'like', 'MAP-%']], 'also' => []],
            'vacuum_carcass_batch' => ['model' => BonelessBatch::class, 'column' => 'code', 'prefix' => 'VC-', 'pad' => 2,
                'packet' => 20, 'where' => [['code', 'like', 'VC-%']], 'also' => []],
            'frozen_carcass_batch' => ['model' => BonelessBatch::class, 'column' => 'code', 'prefix' => 'FC-', 'pad' => 2,
                'packet' => 20, 'where' => [['code', 'like', 'FC-%']], 'also' => []],
            'carton_shipment' => ['model' => \App\Models\CartonShipment::class, 'column' => 'code', 'prefix' => 'SH-', 'pad' => 3,
                'packet' => 20, 'where' => [], 'also' => []],
            'boti' => $plain(BotiProcessingRecord::class, 'processing_number', 'BOTI-', 50),
            'offal_recovery' => $plain(OffalRecovery::class, 'recovery_number', 'OR-', 50),
            'meat_allocation' => $plain(MeatAllocation::class, 'allocation_number', 'MA-', 50),
            'carton' => $plain(Carton::class, 'carton_number', 'CTN-', 200),
            'packet' => $plain(Packet::class, 'packet_number', 'PKT-', 200),
            'storage_session' => $plain(StorageSession::class, 'session_number', 'SESS-', 50),
            'requirement' => $plain(Requirement::class, 'requirement_code', 'REQ-', 10),
            'proposal' => $plain(Proposal::class, 'proposal_number', 'PROP-', 10),
            'shipment' => $plain(Shipment::class, 'shipment_number', 'SHP-', 10),
            'dispatch' => $plain(Dispatch::class, 'dispatch_number', 'DSP-', 50),
            'supplier_settlement' => $plain(SupplierSettlement::class, 'settlement_number', 'SETL-', 10),
            // "{Sales Order}-LOT-001": one series for all lots (as before),
            // only the sales-order part in front changes.
            'lot' => ['model' => Lot::class, 'column' => 'lot_code', 'prefix' => null, 'pad' => 3,
                'packet' => 10, 'where' => [], 'also' => []],
            // Slaughter without a lot: "16-sep-26/Belt-1/001" — the serial is
            // animal_sequence_number, one series for all of them.
            'slaughter' => ['model' => SlaughterRecord::class, 'column' => 'animal_sequence_number', 'prefix' => null,
                'pad' => 3, 'packet' => 200, 'where' => [], 'also' => [], 'numeric' => true],
        ];

        foreach (self::STORAGE_UNIT_PREFIX as $type => $prefix) {
            $series['storage_unit.'.$type] = [
                'model' => StorageUnit::class, 'column' => 'unit_code', 'prefix' => $prefix.'-', 'pad' => 4,
                'packet' => 10, 'where' => ['type' => $type], 'also' => [],
            ];
        }

        return $series;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::table());
    }

    public static function get(string $key): array
    {
        $all = self::table();
        if (! isset($all[$key])) {
            throw new InvalidArgumentException("Unknown number series: {$key}");
        }

        return $all[$key] + ['numeric' => false, 'key' => $key];
    }

    public static function packetSize(string $key): int
    {
        return self::get($key)['packet'];
    }

    /** "CUST-0007" for a series with a fixed prefix. */
    public static function format(string $key, int $n): string
    {
        $s = self::get($key);

        return $s['prefix'].str_pad((string) $n, $s['pad'], '0', STR_PAD_LEFT);
    }

    /**
     * Highest number this series already used in this database (0 if none):
     * the trailing number of each code, so "SO-0005-LOT-012" counts as 12
     * and "CUST-UNDEFINED" is skipped. Also never below max(id), which is
     * where the old "max(id) + 1" numbering left off.
     */
    public static function maxUsed(string $key): int
    {
        $s = self::get($key);
        $query = $s['model']::query()->where($s['where']);

        if ($s['numeric']) {
            return (int) ($s['model']::query()->max($s['column']) ?? 0);
        }

        $max = 0;
        foreach ((clone $query)->whereNotNull($s['column'])->pluck($s['column']) as $code) {
            if (preg_match('/(\d+)\s*$/', (string) $code, $m) && (int) $m[1] > $max) {
                $max = (int) $m[1];
            }
        }
        if (in_array($key, self::ID_BASED, true)) {
            $max = max($max, (int) ($s['model']::query()->max('id') ?? 0));
        }

        return $max;
    }

    /** Series that used "max(id) + 1" before (all but doctor, meat checker, storage units). */
    private const ID_BASED = [
        'customer', 'supplier', 'gate_entry', 'grn', 'barn_allocation', 'livestock_inspection',
        'veterinary_inspection', 'boneless', 'boti', 'offal_recovery', 'meat_allocation', 'carton',
        'packet', 'storage_session', 'requirement', 'proposal', 'shipment', 'dispatch',
        'supplier_settlement', 'lot',
    ];

    /** Is number $n of this series already on a row here? */
    public static function taken(string $key, int $n): bool
    {
        $s = self::get($key);
        $query = $s['model']::query()->where($s['where']);

        if ($key === 'slaughter') {
            return $query->whereNull('lot_id')->where('animal_sequence_number', $n)->exists();
        }
        if ($key === 'lot') {
            return $query->where('lot_code', 'like', '%-LOT-'.str_pad((string) $n, 3, '0', STR_PAD_LEFT))->exists();
        }

        $query->where(function ($q) use ($s, $n) {
            $q->where($s['column'], $s['prefix'].str_pad((string) $n, $s['pad'], '0', STR_PAD_LEFT));
            foreach ($s['also'] as $column => $prefix) {
                $q->orWhere($column, $prefix.str_pad((string) $n, $s['pad'], '0', STR_PAD_LEFT));
            }
        });

        return $query->exists();
    }
}
