<?php

namespace App\Http\Controllers;

use App\Models\CarcassWeightRecord;
use App\Models\Customer;
use App\Models\SlaughterRecord;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Support\Numbering;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        return Customer::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = "%{$request->search}%";
                $q->where(fn ($q2) => $q2->where('company_name', 'like', $term)
                    ->orWhere('customer_name', 'like', $term)
                    ->orWhere('customer_code', 'like', $term));
            })
            ->latest()
            ->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        $data['customer_code'] ??= Numbering::code('customer');

        return Customer::create($this->fillEmpty($data, true));
    }

    /** Client list 8-12-2026 point 15 — a customer added by name only (details later in Setups > Customer). */
    public static function createByName(string $name): Customer
    {
        return Customer::create((new self)->fillEmpty([
            'customer_name' => $name,
            'customer_code' => Numbering::code('customer'),
        ], true));
    }

    public function show(Customer $customer)
    {
        return $customer->load([
            'contactPersons', 'discussionNotes', 'attachments',
            'requirements', 'proposals', 'purchaseOrders', 'salesOrders',
        ]);
    }

    public function update(Request $request, Customer $customer)
    {
        $data = $request->validate($this->rules($customer->id));
        $customer->update($this->fillEmpty($data, false));

        return $customer;
    }

    public function destroy(Customer $customer)
    {
        if ($count = $this->linkedRecordCount($customer)) {
            return response()->json([
                'message' => "Cannot delete this customer — {$count} Slaughter/Carcass Weight record(s) already have tags assigned to it. Reassign or remove those first.",
            ], 422);
        }

        $customer->delete();

        return response()->noContent();
    }

    // Screenshot 21 — same reasoning as SupplierController's own
    // linkedRecordCount: a customer already referenced by production data
    // must not be deletable, or those records are left pointing at a
    // customer id that no longer exists.
    private function linkedRecordCount(Customer $customer): int
    {
        $slaughterCount = SlaughterRecord::where('customer_id', $customer->id)
            ->orWhereJsonContains('customer_ids', $customer->id)
            ->count();

        $carcassWeightCount = CarcassWeightRecord::where('customer_id', $customer->id)
            ->orWhereNotNull('piece_customers')
            ->get(['id', 'customer_id', 'piece_customers'])
            ->filter(fn ($c) => $c->customer_id === $customer->id
                || in_array($customer->id, array_values($c->piece_customers ?? [])))
            ->count();

        return $slaughterCount + $carcassWeightCount;
    }

    // Optional fields left empty arrive as null (ConvertEmptyStringsToNull), but
    // these columns are NOT NULL in the database: store them as '' (or the
    // default choice) so only the name is really required.
    private const TEXT_NOT_NULL = ['company_name', 'contact_person', 'email', 'mobile', 'industry_type', 'customer_category', 'currency', 'payment_terms', 'billing_address', 'shipping_address', 'country', 'city'];

    private const CHOICE_DEFAULTS = [
        'customer_type' => 'Local',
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

    private function rules(?int $ignoreId = null): array
    {
        return [
            'customer_code' => ['nullable', 'string', 'max:255', Rule::unique('customers', 'customer_code')->ignore($ignoreId)],
            'customer_type' => ['nullable', Rule::in(['Local', 'International'])],
            'company_name' => ['nullable', 'string', 'max:255'],
            'customer_name' => ['required', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'designation' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email'],
            'mobile' => ['nullable', 'string', 'max:11', 'regex:/^[0-9]+$/'],
            'landline' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:255'],
            'industry_type' => ['nullable', 'string', 'max:255'],
            'customer_category' => ['nullable', 'string', 'max:255'],
            'tax_registration_number' => ['nullable', 'string', 'max:255'],
            'currency' => ['nullable', 'string', 'max:10'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'billing_address' => ['nullable', 'string'],
            'shipping_address' => ['nullable', 'string'],
            'country' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['Active', 'Inactive'])],
            'remarks' => ['nullable', 'string'],
        ];
    }
}
