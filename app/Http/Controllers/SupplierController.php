<?php

namespace App\Http\Controllers;

use App\Models\CarcassWeightRecord;
use App\Models\SlaughterRecord;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Support\Numbering;
use App\Support\UniqueName;

class SupplierController extends Controller
{
    public function index(Request $request)
    {
        return Supplier::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = "%{$request->search}%";
                $q->where(fn ($q2) => $q2->where('company_name', 'like', $term)
                    ->orWhere('supplier_name', 'like', $term)
                    ->orWhere('supplier_code', 'like', $term));
            })
            ->latest()
            ->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules(null, true));
        $data['supplier_name'] = trim($data['supplier_name']);
        $data['supplier_code'] ??= Numbering::code('supplier');
        $data['company_name'] ??= $data['supplier_name'];
        $data['city'] ??= 'N/A';
        $data['country'] ??= 'N/A';
        $data['currency'] ??= 'PKR';
        $data['status'] ??= 'Active';

        return Supplier::create($this->fillEmpty($data, true));
    }

    /**
     * Client list 8-12-2026 points 1 / 5 — a supplier added by name only
     * (details filled in later on Setups > Supplier). Name must be unique.
     */
    public static function createByName(string $name): Supplier
    {
        $self = new self;

        return Supplier::create($self->fillEmpty([
            'supplier_name' => $name,
            'supplier_code' => Numbering::code('supplier'),
            'company_name' => $name,
            'city' => 'N/A',
            'country' => 'N/A',
            'currency' => 'PKR',
            'status' => 'Active',
        ], true));
    }

    public function show(Supplier $supplier)
    {
        return $supplier->load(['contactPersons', 'attachments', 'livestockSupplyRecords', 'quotations', 'purchaseOrders']);
    }

    public function update(Request $request, Supplier $supplier)
    {
        // Client list 8-12-2026 point 1 — a supplier's name must be its own;
        // checked only when the name changes, so a pair of same-name
        // suppliers made before this rule can still be edited.
        $renamed = mb_strtolower(trim((string) $request->input('supplier_name'))) !== mb_strtolower(trim((string) $supplier->supplier_name));
        $data = $request->validate($this->rules($supplier->id, $renamed));
        if (isset($data['supplier_name'])) {
            $data['supplier_name'] = trim($data['supplier_name']);
        }
        $supplier->update($this->fillEmpty($data, false));

        return $supplier;
    }

    public function destroy(Supplier $supplier)
    {
        if ($count = $this->linkedRecordCount($supplier)) {
            return response()->json([
                'message' => "Cannot delete this supplier — {$count} Slaughter/Carcass Weight record(s) already have tags assigned to it. Reassign or remove those first.",
            ], 422);
        }

        $supplier->delete();

        return response()->noContent();
    }

    // Screenshot 21 — a supplier already referenced by production data
    // (a Slaughter record's supplier_id/supplier_ids, or a Carcass Weight
    // record's supplier_id/piece_suppliers) must not be deletable, or those
    // records are left pointing at a supplier id that no longer exists —
    // the same kind of orphaned reference that caused the stale
    // company_name/"ABC" issue. piece_suppliers is a JSON object (piece
    // code => supplier id), so it's checked in PHP rather than SQL.
    private function linkedRecordCount(Supplier $supplier): int
    {
        $slaughterCount = SlaughterRecord::where('supplier_id', $supplier->id)
            ->orWhereJsonContains('supplier_ids', $supplier->id)
            ->count();

        $carcassWeightCount = CarcassWeightRecord::where('supplier_id', $supplier->id)
            ->orWhereNotNull('piece_suppliers')
            ->get(['id', 'supplier_id', 'piece_suppliers'])
            ->filter(fn ($c) => $c->supplier_id === $supplier->id
                || in_array($supplier->id, array_values($c->piece_suppliers ?? [])))
            ->count();

        return $slaughterCount + $carcassWeightCount;
    }

    // Optional fields left empty arrive as null (ConvertEmptyStringsToNull), but
    // these columns are NOT NULL in the database: store them as '' (or the
    // default choice) so only the name is really required.
    private const TEXT_NOT_NULL = ['company_name', 'contact_person', 'cnic_or_registration_no', 'mobile', 'email', 'address', 'city', 'country', 'payment_terms', 'currency'];

    private const CHOICE_DEFAULTS = [
        'supplier_type' => 'Individual Farmer',
    ];

    private function fillEmpty(array $data, bool $creating): array
    {
        foreach (self::TEXT_NOT_NULL as $col) {
            if ($creating ? ! isset($data[$col]) : (array_key_exists($col, $data) && $data[$col] === null)) {
                $data[$col] = '';
            }
        }
        foreach (self::CHOICE_DEFAULTS as $col => $default) {
            if ($creating ? ! isset($data[$col]) : (array_key_exists($col, $data) && $data[$col] === null)) {
                $data[$col] = $default;
            }
        }

        return $data;
    }

    private function rules(?int $ignoreId = null, bool $checkName = true): array
    {
        return [
            'supplier_code' => ['nullable', 'string', 'max:255', Rule::unique('suppliers', 'supplier_code')->ignore($ignoreId)],
            'supplier_type' => ['nullable', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'supplier_name' => array_merge(['required', 'string', 'max:255'],
                $checkName ? [UniqueName::rule(Supplier::class, $ignoreId, [], 'supplier_name')] : []),
            'contact_person' => ['nullable', 'string', 'max:255'],
            'cnic_or_registration_no' => ['nullable', 'string', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:11', 'regex:/^[0-9]+$/'],
            'email' => ['nullable', 'email'],
            'address' => ['nullable', 'string'],
            'city' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:255'],
            'tax_registration_number' => ['nullable', 'string', 'max:255'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'bank_details' => ['nullable', 'string'],
            'currency' => ['nullable', 'string', 'max:10'],
            'status' => ['nullable', Rule::in(['Active', 'Inactive'])],
            'remarks' => ['nullable', 'string'],
        ];
    }
}
