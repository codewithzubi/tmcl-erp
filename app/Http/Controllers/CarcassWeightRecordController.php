<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\LogsEvents;
use App\Models\CaptureEvidence;
use App\Models\CarcassWeightRecord;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CarcassWeightRecordController extends Controller
{
    use LogsEvents;

    public function index(Request $request)
    {
        return CarcassWeightRecord::with('slaughterRecord')
            ->when($request->filled('slaughter_record_id'), fn ($q) => $q->where('slaughter_record_id', $request->slaughter_record_id))
            ->latest()
            ->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        $data = $this->applyQuarterSplit($data);

        $record = CarcassWeightRecord::create($data);
        CaptureEvidence::linkToRecord($record);
        $this->logEvent('Carcass Weight', 'Carcass Weight', $record->id, 'Create');

        return $record;
    }

    public function show(CarcassWeightRecord $carcassWeightRecord)
    {
        return $carcassWeightRecord->load('slaughterRecord');
    }

    // "Locked" no longer blocks editing/deleting — a user who wants to
    // unlock a finalized weight now does so simply by editing it (the Edit
    // form clears the lock as part of saving; see the frontend's
    // handleEditSubmit).
    public function update(Request $request, CarcassWeightRecord $carcassWeightRecord)
    {
        $data = $request->validate($this->rules($carcassWeightRecord->id));
        $data = $this->applyQuarterSplit($data);
        $carcassWeightRecord->update($data);
        CaptureEvidence::linkToRecord($carcassWeightRecord);
        $this->logEvent('Carcass Weight', 'Carcass Weight', $carcassWeightRecord->id, 'Update', json_encode($data));

        return $carcassWeightRecord;
    }

    public function destroy(CarcassWeightRecord $carcassWeightRecord)
    {
        $this->logEvent('Carcass Weight', 'Carcass Weight', $carcassWeightRecord->id, 'Delete');
        $carcassWeightRecord->delete();

        return response()->noContent();
    }

    // Dedicated lock/unlock actions, mirroring the Lot hold/release pattern —
    // toggling the lock must work even while the record is locked.
    public function lock(CarcassWeightRecord $carcassWeightRecord)
    {
        $carcassWeightRecord->update(['locked' => true]);
        $this->logEvent('Carcass Weight', 'Carcass Weight', $carcassWeightRecord->id, 'Approve', 'Locked');

        return $carcassWeightRecord;
    }

    public function unlock(CarcassWeightRecord $carcassWeightRecord)
    {
        $carcassWeightRecord->update(['locked' => false]);
        $this->logEvent('Carcass Weight', 'Carcass Weight', $carcassWeightRecord->id, 'Reject', 'Unlocked');

        return $carcassWeightRecord;
    }

    // Approval is its own workflow, independent of the weight-data lock —
    // a locked (finalized) record must still be approvable, so this bypasses
    // update()'s "locked records can't be edited" guard on purpose.
    public function approve(CarcassWeightRecord $carcassWeightRecord)
    {
        if ($carcassWeightRecord->in_progress) {
            return response()->json(['message' => 'This animal is still being weighed. Finish the weighing session (Save) first.'], 422);
        }
        $carcassWeightRecord->update(['supervisor_approval' => 'Approved']);
        $this->logEvent('Carcass Weight', 'Carcass Weight', $carcassWeightRecord->id, 'Approve', 'Approved');

        return $carcassWeightRecord;
    }

    // Mirrors the scope document's business rule: hanging weight splits evenly
    // across the four quarters unless a manual override supplies actual values.
    private function applyQuarterSplit(array $data): array
    {
        if (empty($data['manual_override'])) {
            $quarter = round($data['hanging_weight'] / 4, 2);
            $data['left_hind_quarter'] = $quarter;
            $data['right_hind_quarter'] = $quarter;
            $data['left_fore_quarter'] = $quarter;
            $data['right_fore_quarter'] = $quarter;
        }

        $data['final_carcass_weight'] ??= $data['hanging_weight'];

        return $data;
    }

    private function rules(?int $ignoreId = null): array
    {
        return [
            'slaughter_record_id' => ['required', 'exists:slaughter_records,id'],
            'carcass_animal_id' => ['nullable', 'string', 'max:255'],
            'hanging_weight' => ['nullable', 'numeric', 'min:0'],
            'weight_date_time' => ['nullable', 'date'],
            'scale_id' => ['nullable', 'string', 'max:255'],
            'left_hind_quarter' => ['nullable', 'numeric', 'min:0'],
            'right_hind_quarter' => ['nullable', 'numeric', 'min:0'],
            'left_fore_quarter' => ['nullable', 'numeric', 'min:0'],
            'right_fore_quarter' => ['nullable', 'numeric', 'min:0'],
            'manual_override' => ['boolean'],
            'supervisor_approval' => ['nullable', Rule::in(['Pending', 'Approved', 'Rejected'])],
            'final_carcass_weight' => ['nullable', 'numeric', 'min:0'],
            'gender' => ['nullable', 'string', 'max:255'],
            'specie' => ['nullable', 'string', 'max:255'],
            'breed' => ['nullable', 'string', 'max:255'],
            'age' => ['nullable', 'string', 'max:255'],
            'teeth' => ['nullable', 'string', 'max:255'],
            'hook_weight' => ['nullable', 'numeric', 'min:0'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'locked' => ['boolean'],
            'photo_locked' => ['boolean'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'supplier_id' => ['nullable', 'exists:suppliers,id'],
            'chiller_name' => ['nullable', 'string', 'max:255'],
            'blast_freezer_name' => ['nullable', 'string', 'max:255'],
            'print_tags' => ['nullable', Rule::in(['Full Detail', 'Half Detail'])],
            'cut_type' => ['nullable', Rule::in(['Quarter', 'Dual', 'Full Carcass'])],
            'piece_customers' => ['nullable', 'array'],
            'piece_suppliers' => ['nullable', 'array'],
            'piece_chillers' => ['nullable', 'array'],
            'piece_chiller_in_times' => ['nullable', 'array'],
            'piece_blast_freezers' => ['nullable', 'array'],
            'piece_blast_freezer_in_times' => ['nullable', 'array'],
            'piece_freezers' => ['nullable', 'array'],
            'piece_freezer_in_times' => ['nullable', 'array'],
            'piece_photos' => ['nullable', 'array'],
            'piece_weight_locks' => ['nullable', 'array'],
            'in_progress' => ['sometimes', 'boolean'],
        ];
    }
}
