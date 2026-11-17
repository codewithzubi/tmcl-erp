<?php

namespace App\Http\Controllers;

use App\Models\StorageUnit;
use App\Support\NextCode;
use App\Support\UniqueName;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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
        if (empty($data['unit_code'])) {
            $data['unit_code'] = NextCode::for(
                StorageUnit::class,
                'unit_code',
                self::CODE_PREFIX[$data['type']],
                ['type' => $data['type']],
            );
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
        $storageUnit->update($data);

        return $storageUnit;
    }

    public function destroy(StorageUnit $storageUnit)
    {
        $storageUnit->delete();

        return response()->noContent();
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
            'capacity_kg' => ['required', 'numeric', 'min:0'],
            'occupied_kg' => ['nullable', 'numeric', 'min:0'],
            'min_temp' => ['nullable', 'numeric'],
            'max_temp' => ['nullable', 'numeric'],
            'target_temp' => ['nullable', 'numeric'],
            'status' => ['nullable', Rule::in(['Active', 'Inactive'])],
        ];
    }
}
