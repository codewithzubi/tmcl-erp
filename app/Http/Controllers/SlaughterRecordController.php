<?php

namespace App\Http\Controllers;

use App\Support\Sync\SyncOutbox;
use App\Http\Controllers\Concerns\AuthorizesWithCredentials;
use App\Http\Controllers\Concerns\LogsEvents;
use App\Models\CarcassWeightRecord;
use App\Models\ExportEntry;
use App\Models\MeatTransferEntry;
use App\Models\SlaughterRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Support\Numbering;

class SlaughterRecordController extends Controller
{
    use AuthorizesWithCredentials, LogsEvents;

    public function index(Request $request)
    {
        return SlaughterRecord::with('lot')
            ->when($request->filled('lot_id'), fn ($q) => $q->where('lot_id', $request->lot_id))
            ->latest()
            ->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());

        if (empty($data['animal_code']) || empty($data['animal_sequence_number'])) {
            if (!empty($data['lot_id'])) {
                $lot = \App\Models\Lot::find($data['lot_id']);
                // Animals of one lot: numbered inside the lot. With two-way sync the
                // side that created the lot counts from 1, the other from 5001.
                $lotId = (int) $data['lot_id'];
                $seq = Numbering::scoped(
                    'slaughter_lot', $lotId,
                    fn (int $lo, int $hi) => (int) (SlaughterRecord::where('lot_id', $lotId)->whereBetween('animal_sequence_number', [$lo, $hi])->max('animal_sequence_number') ?? 0),
                    fn (int $n) => SlaughterRecord::where('lot_id', $lotId)->where('animal_sequence_number', $n)->exists(),
                );
                $data['animal_sequence_number'] = $seq;
                $data['animal_code'] ??= $lot->lot_code.'-'.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            } else {
                $seq = Numbering::next('slaughter');
                $data['animal_sequence_number'] = $seq;
                // DATE/BELT/SERIAL.NO — e.g. "16-sep-26/Belt-1/001". Serial
                // keeps incrementing globally (not reset per day/belt), same
                // as the plain sequence number this format replaced.
                $date = \Carbon\Carbon::parse($data['slaughter_date'])->format('d-M-y');
                $belt = $data['belt_attachment'] ?? 'NOBELT';
                $serial = str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
                $data['animal_code'] ??= strtolower($date).'/'.$belt.'/'.$serial;
            }
        }

        $record = SlaughterRecord::create($data);
        $this->logEvent('Slaughter', 'Slaughter', $record->id, 'Create', $record->animal_code);

        return $record;
    }

    public function show(SlaughterRecord $slaughterRecord)
    {
        return $slaughterRecord->load(
            'lot', 'offalRecoveries', 'carcassWeightRecords',
            'veterinaryInspections', 'meatDeductions', 'bonelessRecord', 'botiRecord'
        );
    }

    public function update(Request $request, SlaughterRecord $slaughterRecord)
    {
        $data = $request->validate($this->rules($slaughterRecord->id));
        $slaughterRecord->update($data);
        $this->logEvent('Slaughter', 'Slaughter', $slaughterRecord->id, 'Update', json_encode($data));

        return $slaughterRecord;
    }

    // 20 Oct 2026 point 3 — Reopen is password protected: whoever enters
    // their email/password here is the one recorded as reopening it.
    public function reopen(Request $request, SlaughterRecord $slaughterRecord)
    {
        $authorizer = $this->authorizeWithCredentials($request, 'slaughter', 'slaughter', 'reopen-slaughter');
        $data = $request->validate(['reopened_at' => ['nullable', 'date']]);

        if ($slaughterRecord->processing_status !== 'Completed') {
            abort(409, 'Only an ended (Completed) slaughter can be reopened.');
        }

        $slaughterRecord->update([
            'processing_status' => 'In Progress',
            'reopened_at' => $data['reopened_at'] ?? now(),
            'reopened_by' => $authorizer->name,
        ]);
        $this->logEvent(
            'Slaughter', 'Slaughter', $slaughterRecord->id, 'Update',
            json_encode(['reopened' => $slaughterRecord->animal_code, 'reopened_by' => $authorizer->email]),
            $authorizer,
        );

        return $slaughterRecord;
    }

    // 20 Oct 2026 point 14 — move whole animals (a Carcass Weight record and
    // every piece/tag on it) from this Slaughter ID to another one. Both must
    // be In Progress (End Slaughter's chiller/rejection data would go stale
    // otherwise), and an animal with any tag already Meat Transferred or
    // Exported can't move. The frontend recomposes each animal's ID for the
    // new Slaughter (date/destination/...) and sends it as carcass_animal_id.
    public function transferTags(Request $request, SlaughterRecord $slaughterRecord)
    {
        $authorizer = $this->authorizeWithCredentials($request, 'slaughter', 'slaughter', 'transfer-tags');
        $data = $request->validate([
            'to_slaughter_record_id' => ['required', 'integer', 'exists:slaughter_records,id'],
            'records' => ['required', 'array', 'min:1'],
            'records.*.id' => ['required', 'integer', 'distinct'],
            'records.*.carcass_animal_id' => ['required', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $target = SlaughterRecord::findOrFail($data['to_slaughter_record_id']);
        if ($target->id === $slaughterRecord->id) {
            abort(422, 'Choose a different Slaughter ID to transfer to.');
        }
        if ($slaughterRecord->processing_status !== 'In Progress' || $target->processing_status !== 'In Progress') {
            abort(409, 'Both Slaughter IDs must be In Progress. Reopen a completed one first.');
        }

        $ids = array_column($data['records'], 'id');
        $records = CarcassWeightRecord::whereIn('id', $ids)
            ->where('slaughter_record_id', $slaughterRecord->id)
            ->get();
        if ($records->count() !== count($ids)) {
            abort(422, 'Some of the selected animals do not belong to '.$slaughterRecord->animal_code.'.');
        }

        // A tag allocation's tagId starts with the animal's serial number
        // ("serialNo/pieceCode/..."), the one segment that never changes.
        $usedSerials = collect()
            ->merge(MeatTransferEntry::where('slaughter_record_id', $slaughterRecord->id)->pluck('tag_allocations'))
            ->merge(ExportEntry::where('slaughter_record_id', $slaughterRecord->id)->pluck('tag_allocations'))
            ->flatten(1)
            ->map(fn ($a) => explode('/', (string) ($a['tagId'] ?? ''))[0])
            ->filter()
            ->unique();
        $blocked = $records->filter(fn ($r) => $usedSerials->contains(explode('/', $r->carcass_animal_id)[0]));
        if ($blocked->isNotEmpty()) {
            abort(409, 'Already transferred out (Meat Transfer/Export): '.$blocked->pluck('carcass_animal_id')->implode(', '));
        }

        $newAnimalIds = collect($data['records'])->pluck('carcass_animal_id', 'id');

        DB::transaction(fn () => $this->moveAnimals($records, $target, $newAnimalIds));

        $this->logEvent(
            'Slaughter', 'Slaughter', $slaughterRecord->id, 'Update',
            json_encode([
                'tags_transferred_from' => $slaughterRecord->animal_code,
                'tags_transferred_to' => $target->animal_code,
                'animals' => $records->map(fn ($r) => explode('/', $r->carcass_animal_id)[0])->values(),
                'reason' => $data['reason'] ?? null,
                'authorized_by' => $authorizer->email,
            ]),
            $authorizer,
        );

        return ['from' => $slaughterRecord->fresh(), 'to' => $target->fresh()];
    }

    // 20 Oct 2026 point 14 — merge this Slaughter ID into another one: every
    // animal and every row linked to it moves to the target, its suppliers/
    // customers join the target's, then it is deleted. The target's own
    // header (doctor, agent, remarks, End Slaughter data...) is kept; this
    // one's full snapshot goes into the Event Log first. Only between two In
    // Progress IDs, and not once anything here was Meat Transferred/Exported.
    public function merge(Request $request, SlaughterRecord $slaughterRecord)
    {
        $authorizer = $this->authorizeWithCredentials($request, 'slaughter', 'slaughter', 'merge-slaughter');
        $data = $request->validate([
            'into_slaughter_record_id' => ['required', 'integer', 'exists:slaughter_records,id'],
            'records' => ['present', 'array'],
            'records.*.id' => ['required', 'integer', 'distinct'],
            'records.*.carcass_animal_id' => ['required', 'string', 'max:255'],
        ]);

        $target = SlaughterRecord::findOrFail($data['into_slaughter_record_id']);
        if ($target->id === $slaughterRecord->id) {
            abort(422, 'Choose a different Slaughter ID to merge into.');
        }
        if ($slaughterRecord->processing_status !== 'In Progress' || $target->processing_status !== 'In Progress') {
            abort(409, 'Both Slaughter IDs must be In Progress. Reopen a completed one first.');
        }
        if (MeatTransferEntry::where('slaughter_record_id', $slaughterRecord->id)->exists()
            || ExportEntry::where('slaughter_record_id', $slaughterRecord->id)->exists()) {
            abort(409, $slaughterRecord->animal_code.' already has Meat Transfer/Export entries and cannot be merged.');
        }

        $records = CarcassWeightRecord::where('slaughter_record_id', $slaughterRecord->id)->get();
        $newAnimalIds = collect($data['records'])->pluck('carcass_animal_id', 'id');
        if ($records->pluck('id')->sort()->values()->all() !== $newAnimalIds->keys()->map(fn ($id) => (int) $id)->sort()->values()->all()) {
            abort(409, 'The animals on '.$slaughterRecord->animal_code.' changed. Refresh and try again.');
        }

        $snapshot = $slaughterRecord->toArray();

        DB::transaction(function () use ($slaughterRecord, $target, $records, $newAnimalIds) {
            $this->moveAnimals(
                $records, $target, $newAnimalIds,
                $slaughterRecord->supplier_ids ?: [$slaughterRecord->supplier_id],
                $slaughterRecord->customer_ids ?: [$slaughterRecord->customer_id],
            );
            foreach ([
                'offal_recoveries', 'veterinary_inspections', 'meat_deductions', 'storage_transfers',
                'slaughtering_report_entries', 'boneless_processing_records', 'boti_processing_records',
            ] as $table) {
                $movedIds = DB::table($table)->where('slaughter_record_id', $slaughterRecord->id)->pluck('id')->all();
                DB::table($table)->whereIn('id', $movedIds)->update(['slaughter_record_id' => $target->id]); // sync: recorded
                SyncOutbox::recordRows($table, $movedIds, ['slaughter_record_id']);
            }
            $slaughterRecord->delete();
        });

        $this->logEvent(
            'Slaughter', 'Slaughter', $target->id, 'Update',
            json_encode([
                'merged_from' => $slaughterRecord->animal_code,
                'merged_into' => $target->animal_code,
                'animals' => $records->map(fn ($r) => explode('/', $r->carcass_animal_id)[0])->values(),
                'authorized_by' => $authorizer->email,
                'merged_record_snapshot' => $snapshot,
            ]),
            $authorizer,
        );

        return $target->fresh();
    }

    // Shared by transferTags/merge: re-point the given Carcass Weight records
    // at $target with their recomposed IDs, and widen $target's supplier/
    // customer lists to cover everything that moved in. Call inside a transaction.
    private function moveAnimals($records, SlaughterRecord $target, $newAnimalIds, array $extraSupplierIds = [], array $extraCustomerIds = []): void
    {
        $supplierIds = collect($target->supplier_ids ?: [$target->supplier_id])->merge($extraSupplierIds);
        $customerIds = collect($target->customer_ids ?: [$target->customer_id])->merge($extraCustomerIds);

        foreach ($records as $record) {
            $record->update([
                'slaughter_record_id' => $target->id,
                'carcass_animal_id' => $newAnimalIds[$record->id],
            ]);
            $supplierIds = $supplierIds->merge([$record->supplier_id])->merge(array_values($record->piece_suppliers ?? []));
            $customerIds = $customerIds->merge([$record->customer_id])->merge(array_values($record->piece_customers ?? []));
        }

        $supplierIds = $supplierIds->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $customerIds = $customerIds->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $target->update([
            'supplier_ids' => $supplierIds->count() > 1 ? $supplierIds->all() : $target->supplier_ids,
            'customer_ids' => $customerIds->count() > 1 ? $customerIds->all() : $target->customer_ids,
        ]);
    }

    public function destroy(SlaughterRecord $slaughterRecord)
    {
        try {
            $slaughterRecord->delete();
        } catch (\Illuminate\Database\QueryException $e) {
            if ((int) $e->getCode() === 23000) {
                abort(409, 'This animal has Boneless/Boti processing records linked to it and cannot be deleted. Delete those records first.');
            }
            throw $e;
        }

        $this->logEvent('Slaughter', 'Slaughter', $slaughterRecord->id, 'Delete', $slaughterRecord->animal_code);

        return response()->noContent();
    }

    private function rules(?int $ignoreId = null): array
    {
        return [
            'animal_code' => ['nullable', 'string', 'max:255', Rule::unique('slaughter_records', 'animal_code')->ignore($ignoreId)],
            'lot_id' => ['nullable', 'exists:lots,id'],
            'sales_order_number' => ['nullable', 'string', 'max:255'],
            'animal_sequence_number' => ['nullable', 'integer', 'min:1'],
            'slaughter_date' => ['nullable', 'date'],
            'start_datetime' => ['nullable', 'date'],
            'slaughter_operator' => ['nullable', 'string', 'max:255'],
            'processing_status' => ['nullable', Rule::in(['In Progress', 'Completed'])],
            'remarks' => ['nullable', 'string'],
            'supplier_id' => ['nullable', 'exists:suppliers,id'],
            'supplier_ids' => ['nullable', 'array'],
            'supplier_ids.*' => ['integer', 'exists:suppliers,id'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'customer_ids' => ['nullable', 'array'],
            'customer_ids.*' => ['integer', 'exists:customers,id'],
            'agent' => ['nullable', 'string', 'max:255'],
            'doctor' => ['nullable', 'string', 'max:255'],
            'meat_checker' => ['nullable', 'string', 'max:255'],
            'destination' => ['nullable', 'string', 'max:255'],
            'final_product' => ['nullable', 'string', 'max:255'],
            'planned_chiller' => ['nullable', 'string', 'max:255'],
            'belt_attachment' => ['nullable', 'string', 'max:255'],
            'carcass_type' => ['nullable', 'string', 'max:255'],
            'teeth' => ['nullable', 'string', 'max:255'],
            'age' => ['nullable', 'string', 'max:255'],
            'gender' => ['nullable', 'string', 'max:255'],
            'specie' => ['nullable', 'string', 'max:255'],
            'breed' => ['nullable', 'string', 'max:255'],
            'attachment_path' => ['nullable', 'string', 'max:255'],
            'attachment_type' => ['nullable', 'string', 'max:100'],
            'attachment_data' => ['nullable', 'string'],
            'attachment_title' => ['nullable', 'string', 'max:255'],
            'attachment_description' => ['nullable', 'string'],
            'end_slaughter_at' => ['nullable', 'date'],
            'reopened_at' => ['nullable', 'date'],
            'reopened_by' => ['nullable', 'string', 'max:255'],
            'rejection_weight' => ['nullable', 'numeric', 'min:0'],
            'final_weight' => ['nullable', 'numeric', 'min:0'],
            'custom_adjustments' => ['nullable', 'array'],
            'custom_adjustments.*.title' => ['nullable', 'string', 'max:255'],
            'custom_adjustments.*.amount' => ['nullable', 'numeric'],
            // Also camelCase, same reason as rejected_pieces_entries.* below.
            'custom_adjustments.*.supplierId' => ['nullable', 'string', 'max:255'],
            'rejected_pieces_entries' => ['nullable', 'array'],
            'rejected_pieces_entries.*.title' => ['nullable', 'string', 'max:255'],
            'rejected_pieces_entries.*.pieces' => ['nullable', 'integer', 'min:0'],
            'rejected_pieces_entries.*.weight' => ['nullable', 'numeric', 'min:0'],
            // Note: this blob's sub-fields are sent camelCase, unlike most of
            // the API, since rejected_pieces_entries is passed straight
            // through from the frontend's own object shape (see
            // slaughterRecordToApi) rather than being remapped key-by-key.
            'rejected_pieces_entries.*.reweighedWeight' => ['nullable', 'numeric', 'min:0'],
            'rejected_pieces_entries.*.supplierId' => ['nullable', 'string', 'max:255'],
            'offal_entries' => ['nullable', 'array'],
            'offal_entries.*.supplier_id' => ['nullable', 'exists:suppliers,id'],
            'offal_entries.*.pieces' => ['nullable', 'integer', 'min:0'],
            'offal_entries.*.offal_collector_id' => ['nullable', 'exists:offal_collectors,id'],
            'offal_entries.*.comments' => ['nullable', 'string'],
            'rejected_piece_ids' => ['nullable', 'array'],
            'rejected_piece_ids.*' => ['string', 'max:255'],
            'supplier_rejection_recoveries' => ['nullable', 'array'],
            're_weight_entries' => ['nullable', 'array'],
            're_weight_entries.*.tag_id' => ['nullable', 'string', 'max:255'],
            're_weight_entries.*.original_weight' => ['nullable', 'numeric', 'min:0'],
            're_weight_entries.*.new_weight' => ['nullable', 'numeric', 'min:0'],
            'chiller_transfers' => ['nullable', 'array'],
            'chiller_transfers.*.chiller_name' => ['nullable', 'string', 'max:255'],
            'chiller_transfers.*.chiller_in_time' => ['nullable', 'string', 'max:255'],
            'chiller_transfers.*.plan_duration_hours' => ['nullable', 'numeric', 'min:0'],
            'blast_freezer_transfers' => ['nullable', 'array'],
            'blast_freezer_transfers.*.blast_freezer_name' => ['nullable', 'string', 'max:255'],
            'blast_freezer_transfers.*.blast_freezer_in_time' => ['nullable', 'string', 'max:255'],
            'blast_freezer_transfers.*.plan_duration_hours' => ['nullable', 'numeric', 'min:0'],
            'chiller_transfer_qty' => ['nullable', 'numeric', 'min:0'],
            'blast_freezer_transfer_qty' => ['nullable', 'numeric', 'min:0'],
            'boti_transfer_qty' => ['nullable', 'numeric', 'min:0'],
            'boneless_transfer_qty' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
