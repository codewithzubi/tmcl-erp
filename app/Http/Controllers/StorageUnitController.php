<?php

namespace App\Http\Controllers;

use App\Models\StorageUnit;
use App\Support\UniqueName;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Support\Numbering;

class StorageUnitController extends Controller
{
    // Unit code prefix per type — CH-0001, BF-0001, FZ-0001.
    private const CODE_PREFIX = [
        'Chiller' => 'CH',
        'Blast Freezer' => 'BF',
        'Freezer' => 'FZ',
    ];

    public function index(Request $request)
    {
        return StorageUnit::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules($request));
        $data['name'] = trim($data['name']);
        $data['occupied_kg'] ??= 0;
        $data['capacity_kg'] ??= 0;
        if (empty($data['unit_code'])) {
            $data['unit_code'] = Numbering::code('storage_unit.'.$data['type']);
        }

        return StorageUnit::create($data);
    }

    public function show(StorageUnit $storageUnit)
    {
        return $storageUnit->load('sessions');
    }

    public function update(Request $request, StorageUnit $storageUnit)
    {
        $data = $request->validate($this->rules($request, $storageUnit->id));
        $data['name'] = trim($data['name']);
        if (! isset($data['capacity_kg'])) {
            unset($data['capacity_kg']); // keeps the old value
        }
        $storageUnit->update($data);

        return $storageUnit;
    }

    public function destroy(StorageUnit $storageUnit)
    {
        $storageUnit->delete();

        return response()->noContent();
    }

    // Occupancy changes arrive as deltas ("+800 kg", "-200 kg"), never as a
    // whole new number, and are applied under a row lock — so two PCs
    // changing the same unit at once both count. Written with save() (not
    // increment()) so model events, and the sync outbox, see the change.
    public function adjust(Request $request, StorageUnit $storageUnit)
    {
        $data = $request->validate(['delta_kg' => ['required', 'numeric']]);

        return DB::transaction(function () use ($storageUnit, $data) {
            $unit = StorageUnit::whereKey($storageUnit->id)->lockForUpdate()->firstOrFail();
            $this->applyDelta($unit, (float) $data['delta_kg']);

            return $unit;
        });
    }

    // Several units in one go (End Slaughter, Meat Transfer source+destination):
    // all change or none do. Units are found by type + name (trimmed,
    // case-insensitive), the way the app refers to them.
    public function adjustBatch(Request $request)
    {
        $data = $request->validate([
            'changes' => ['required', 'array', 'min:1'],
            'changes.*.type' => ['required', Rule::in(array_keys(self::CODE_PREFIX))],
            'changes.*.name' => ['required', 'string'],
            'changes.*.delta_kg' => ['required', 'numeric'],
        ]);

        return DB::transaction(function () use ($data) {
            $resolved = [];
            foreach ($data['changes'] as $change) {
                $unit = StorageUnit::where('type', $change['type'])
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($change['name']))])
                    ->lockForUpdate()
                    ->first();
                if (! $unit) {
                    throw ValidationException::withMessages([
                        'changes' => [sprintf('%s "%s" was not found on the server.', $change['type'], trim($change['name']))],
                    ]);
                }
                $resolved[] = [$unit, (float) $change['delta_kg']];
            }

            $updated = [];
            foreach ($resolved as [$unit, $delta]) {
                // The same unit may appear twice; re-read the in-memory copy
                // already locked so both deltas accumulate.
                $unit = $updated[$unit->id] ?? $unit;
                $this->applyDelta($unit, $delta);
                $updated[$unit->id] = $unit;
            }

            return array_values($updated);
        });
    }

    private function applyDelta(StorageUnit $unit, float $delta): void
    {
        $unit->occupied_kg = max(0, round((float) $unit->occupied_kg + $delta, 2));
        $unit->save();
    }

    private function rules(Request $request, ?int $ignoreId = null): array
    {
        return [
            'unit_code' => ['nullable', 'string', 'max:255', Rule::unique('storage_units', 'unit_code')->ignore($ignoreId)],
            'type' => ['required', Rule::in(array_keys(self::CODE_PREFIX))],
            'name' => [
                'required', 'string', 'max:255',
                UniqueName::rule(StorageUnit::class, $ignoreId, ['type' => (string) $request->input('type')]),
            ],
            // Client list 8-12-2026 point 39 — capacity is no longer set or
            // checked anywhere; the column stays (old data, older apps) and is
            // still accepted when an older app sends it.
            'capacity_kg' => ['nullable', 'numeric', 'min:0'],
            'occupied_kg' => ['nullable', 'numeric', 'min:0'],
            'min_temp' => ['nullable', 'numeric'],
            'max_temp' => ['nullable', 'numeric'],
            'target_temp' => ['nullable', 'numeric'],
            'status' => ['nullable', Rule::in(['Active', 'Inactive'])],
        ];
    }
}
