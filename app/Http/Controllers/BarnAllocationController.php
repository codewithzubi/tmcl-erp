<?php

namespace App\Http\Controllers;

use App\Models\BarnAllocation;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Support\Numbering;
use App\Support\NumberSeries;

class BarnAllocationController extends Controller
{
    public function index(Request $request)
    {
        return BarnAllocation::with('grn')
            ->when($request->filled('grn_id'), fn ($q) => $q->where('grn_id', $request->grn_id))
            ->latest()
            ->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        if (empty($data['allocation_number']) || empty($data['batch_number'])) {
            // One number for both codes, as before (BA-0007 / BATCH-0007).
            $n = Numbering::next('barn_allocation');
            $data['allocation_number'] ??= NumberSeries::format('barn_allocation', $n);
            $data['batch_number'] ??= 'BATCH-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
        }

        return BarnAllocation::create($data);
    }

    public function show(BarnAllocation $barnAllocation)
    {
        return $barnAllocation->load('grn', 'lots');
    }

    public function update(Request $request, BarnAllocation $barnAllocation)
    {
        $data = $request->validate($this->rules($barnAllocation->id));
        $barnAllocation->update($data);

        return $barnAllocation;
    }

    public function destroy(BarnAllocation $barnAllocation)
    {
        $barnAllocation->delete();

        return response()->noContent();
    }

    private function rules(?int $ignoreId = null): array
    {
        return [
            'allocation_number' => ['nullable', 'string', 'max:255', Rule::unique('barn_allocations', 'allocation_number')->ignore($ignoreId)],
            'grn_id' => ['required', 'exists:grns,id'],
            'barn' => ['nullable', 'string', 'max:255'],
            'batch_number' => ['nullable', 'string', 'max:255', Rule::unique('barn_allocations', 'batch_number')->ignore($ignoreId)],
            'livestock_type' => ['nullable', 'string', 'max:255'],
            'number_of_animals_allocated' => ['nullable', 'integer', 'min:0'],
            'total_weight' => ['nullable', 'numeric', 'min:0'],
            'allocation_date' => ['nullable', 'date'],
            'supervisor' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string'],
            'allocation_status' => ['nullable', Rule::in(['Allocated', 'Moved', 'Completed'])],
        ];
    }
}
