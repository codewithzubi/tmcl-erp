<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\LogsEvents;
use App\Models\BonelessCarton;
use App\Models\CartonMovement;
use App\Models\CartonShipment;
use App\Support\Numbering;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

// 15 Dec 2026 — Further Processing PDF §D–G: cartons move Boneless →
// Blast Freezer / Freezer / Chiller → Loading, and a shipment takes cartons
// at Loading out (Exported). Each carton is in one place at a time; every
// move is kept (carton_movements) so nothing is counted twice or lost.
class CartonMovementController extends Controller
{
    use LogsEvents;

    /** Every carton with what the screens need from its Boneless ID. */
    public function stock(Request $request)
    {
        $request->validate(['location' => ['nullable', Rule::in(BonelessCarton::LOCATIONS)]]);

        return BonelessCarton::query()
            ->join('boneless_batches as b', 'b.id', '=', 'boneless_cartons.boneless_batch_id')
            ->whereNull('b.deleted_at')
            ->when($request->filled('location'), fn ($q) => $q->where('boneless_cartons.location', $request->location))
            ->orderBy('boneless_cartons.carton_code')
            ->get([
                'boneless_cartons.id', 'boneless_cartons.boneless_batch_id', 'boneless_cartons.carton_code',
                'boneless_cartons.cut_type', 'boneless_cartons.gross_weight', 'boneless_cartons.tare_weight',
                'boneless_cartons.net_weight', 'boneless_cartons.locked', 'boneless_cartons.location',
                'boneless_cartons.storage_name', 'boneless_cartons.location_at', 'boneless_cartons.carton_shipment_id',
                'boneless_cartons.weighed_at',
                'b.code as batch_code', 'b.department', 'b.product_name', 'b.cut_type as batch_cut_type',
                'b.customer_id', 'b.consignee', 'b.destination', 'b.container_id', 'b.boneless_date',
                'b.slaughter_date', 'b.supplier_names',
            ]);
    }

    public function movements(Request $request)
    {
        $request->validate([
            'batch_id' => ['nullable', 'integer'],
            'carton_id' => ['nullable', 'integer'],
            'shipment_id' => ['nullable', 'integer'],
        ]);

        return CartonMovement::query()
            ->join('boneless_cartons as c', 'c.id', '=', 'carton_movements.boneless_carton_id')
            ->when($request->filled('batch_id'), fn ($q) => $q->where('carton_movements.boneless_batch_id', $request->batch_id))
            ->when($request->filled('carton_id'), fn ($q) => $q->where('carton_movements.boneless_carton_id', $request->carton_id))
            ->when($request->filled('shipment_id'), fn ($q) => $q->where('carton_movements.carton_shipment_id', $request->shipment_id))
            ->orderByDesc('carton_movements.moved_at')->orderByDesc('carton_movements.id')
            ->limit(5000)
            ->get(['carton_movements.*', 'c.carton_code', 'c.net_weight']);
    }

    public function move(Request $request)
    {
        $data = $request->validate([
            'carton_ids' => ['required', 'array', 'min:1', 'max:2000'],
            'carton_ids.*' => ['integer', 'distinct'],
            'to_location' => ['required', Rule::in(BonelessCarton::MOVE_TARGETS)],
            'to_storage' => ['nullable', 'string', 'max:100'],
            'moved_at' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);
        $to = $data['to_location'];
        $storage = $to === 'Loading' ? null : (trim((string) ($data['to_storage'] ?? '')) ?: null);
        $at = $this->when($data['moved_at'] ?? null);
        $who = $request->user()?->name;

        $moved = DB::transaction(function () use ($data, $to, $storage, $at, $who) {
            $cartons = BonelessCarton::whereIn('id', $data['carton_ids'])->lockForUpdate()->get();
            if ($cartons->count() !== count($data['carton_ids'])) {
                abort(422, 'Some cartons were not found (deleted?). Refresh and try again.');
            }
            foreach ($cartons as $c) {
                if (! $c->locked) {
                    abort(409, "{$c->carton_code} is not locked yet. Lock its weight on the Boneless screen first.");
                }
                if ($c->location === 'Exported') {
                    abort(409, "{$c->carton_code} was already exported.");
                }
                if ($c->carton_shipment_id) {
                    abort(409, "{$c->carton_code} is loaded in a shipment. Take it off the shipment first.");
                }
                if ($c->location === $to && ($c->storage_name ?? null) === $storage) {
                    abort(409, "{$c->carton_code} is already at {$to}".($storage ? " ({$storage})" : '').'.');
                }
            }
            foreach ($cartons as $c) {
                CartonMovement::create([
                    'boneless_carton_id' => $c->id, 'boneless_batch_id' => $c->boneless_batch_id,
                    'from_location' => $c->location, 'from_storage' => $c->storage_name,
                    'to_location' => $to, 'to_storage' => $storage,
                    'moved_at' => $at, 'moved_by' => $who, 'remarks' => $data['remarks'] ?? null,
                ]);
                $c->update(['location' => $to, 'storage_name' => $storage, 'location_at' => $at]);
            }

            return $cartons;
        });

        $kg = number_format((float) $moved->sum('net_weight'), 2, '.', '');
        $codes = $moved->pluck('carton_code')->take(10)->implode(', ').($moved->count() > 10 ? ' …' : '');
        $this->logEvent('Cartons', 'Carton Transfer', $moved->first()->id, 'Update',
            "{$moved->count()} carton(s), {$kg} kg → {$to}".($storage ? " ({$storage})" : '').": {$codes}");

        return ['moved' => $moved->count(), 'net_weight' => (float) $kg];
    }

    public function shipments()
    {
        return CartonShipment::withCount('cartons')->orderByRaw("status = 'Loading' desc")
            ->orderByDesc('loaded_at')->orderByDesc('id')->get();
    }

    // --- Step 1: Load cartons (at Loading, in no shipment yet) into a new shipment.
    public function ship(Request $request)
    {
        $this->authorizeShipments($request, 'shipments', 'add');
        $data = $request->validate($this->detailRules(true) + [
            'carton_ids' => ['required', 'array', 'min:1', 'max:5000'],
            'carton_ids.*' => ['integer', 'distinct'],
            'loaded_at' => ['required', 'date'],
        ]);
        $who = $request->user()?->name;

        $shipment = DB::transaction(function () use ($data, $who) {
            $cartons = $this->loadable($data['carton_ids']);
            $n = Numbering::next('carton_shipment');
            $shipment = CartonShipment::create($this->details($data) + [
                'code' => 'SH-'.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
                'serial' => $n,
                'status' => 'Loading',
                'loaded_at' => $this->when($data['loaded_at']),
                'loaded_by' => $who,
                'created_by' => $who,
            ]);
            foreach ($cartons as $c) {
                $c->update(['carton_shipment_id' => $shipment->id]);
            }
            $this->recount($shipment);

            return $shipment;
        });

        $this->logEvent('Cartons', 'Carton Shipment', $shipment->id, 'Create',
            "{$shipment->code}: {$shipment->carton_count} carton(s), {$shipment->net_weight} kg loaded");

        return response()->json($shipment->loadCount('cartons'), 201);
    }

    public function updateShipment(Request $request, CartonShipment $cartonShipment)
    {
        $this->authorizeShipments($request, 'shipments', 'edit');
        $data = $request->validate($this->detailRules(false) + ['loaded_at' => ['sometimes', 'date']]);
        $changes = $this->details($data);
        if (isset($data['loaded_at'])) {
            $changes['loaded_at'] = $this->when($data['loaded_at']);
        }
        $cartonShipment->update($changes);
        $fields = array_diff(array_keys($cartonShipment->getChanges()), ['updated_at']);
        if ($fields !== []) {
            $this->logEvent('Cartons', 'Carton Shipment', $cartonShipment->id, 'Update', "{$cartonShipment->code}: ".implode(', ', $fields).' changed');
        }

        return $cartonShipment->loadCount('cartons');
    }

    public function addToShipment(Request $request, CartonShipment $cartonShipment)
    {
        $this->authorizeShipments($request, 'shipments', 'edit');
        $data = $request->validate(['carton_ids' => ['required', 'array', 'min:1', 'max:5000'], 'carton_ids.*' => ['integer', 'distinct']]);
        $this->mustBeLoading($cartonShipment);
        $added = DB::transaction(function () use ($data, $cartonShipment) {
            $cartons = $this->loadable($data['carton_ids']);
            foreach ($cartons as $c) {
                $c->update(['carton_shipment_id' => $cartonShipment->id]);
            }
            $this->recount($cartonShipment);

            return $cartons;
        });
        $this->logEvent('Cartons', 'Carton Shipment', $cartonShipment->id, 'Update',
            "{$cartonShipment->code}: loaded ".$added->pluck('carton_code')->implode(', '));

        return $cartonShipment->loadCount('cartons');
    }

    public function removeFromShipment(Request $request, CartonShipment $cartonShipment, BonelessCarton $bonelessCarton)
    {
        $this->authorizeShipments($request, 'shipments', 'edit');
        $this->mustBeLoading($cartonShipment);
        if ((int) $bonelessCarton->carton_shipment_id !== $cartonShipment->id) {
            abort(409, "{$bonelessCarton->carton_code} is not in {$cartonShipment->code}.");
        }
        DB::transaction(function () use ($cartonShipment, $bonelessCarton) {
            $bonelessCarton->update(['carton_shipment_id' => null]);
            $this->recount($cartonShipment);
        });
        $this->logEvent('Cartons', 'Carton Shipment', $cartonShipment->id, 'Update',
            "{$cartonShipment->code}: {$bonelessCarton->carton_code} taken off (back to Loading)");

        return $cartonShipment->loadCount('cartons');
    }

    // --- Step 2: Dispatch → the shipment and its cartons are Exported.
    public function dispatchShipment(Request $request, CartonShipment $cartonShipment)
    {
        $this->authorizeShipments($request, 'dispatch', 'add', ['shipments', 'edit']);
        $data = $request->validate(['shipped_at' => ['required', 'date']]);
        $this->mustBeLoading($cartonShipment);
        $at = $this->when($data['shipped_at']);
        $who = $request->user()?->name;

        DB::transaction(function () use ($cartonShipment, $at, $who) {
            $cartons = BonelessCarton::where('carton_shipment_id', $cartonShipment->id)->lockForUpdate()->get();
            if ($cartons->isEmpty()) {
                abort(409, "{$cartonShipment->code} has no cartons. Load cartons first.");
            }
            foreach ($cartons as $c) {
                CartonMovement::create([
                    'boneless_carton_id' => $c->id, 'boneless_batch_id' => $c->boneless_batch_id,
                    'from_location' => 'Loading', 'from_storage' => $c->storage_name,
                    'to_location' => 'Exported', 'to_storage' => null,
                    'moved_at' => $at, 'moved_by' => $who, 'carton_shipment_id' => $cartonShipment->id,
                ]);
                $c->update(['location' => 'Exported', 'storage_name' => null, 'location_at' => $at]);
            }
            $cartonShipment->update(['status' => 'Exported', 'shipped_at' => $at, 'dispatched_by' => $who]);
            $this->recount($cartonShipment);
        });

        $this->logEvent('Cartons', 'Carton Shipment', $cartonShipment->id, 'Update',
            "{$cartonShipment->code}: dispatched — {$cartonShipment->carton_count} carton(s), {$cartonShipment->net_weight} kg Exported");

        return $cartonShipment->loadCount('cartons');
    }

    /** Cancel a shipment that is still Loading: its cartons stay at Loading, in no shipment. */
    public function cancelShipment(Request $request, CartonShipment $cartonShipment)
    {
        $this->authorizeShipments($request, 'shipments', 'delete');
        $this->mustBeLoading($cartonShipment);
        DB::transaction(function () use ($cartonShipment) {
            BonelessCarton::where('carton_shipment_id', $cartonShipment->id)->get()->each->update(['carton_shipment_id' => null]);
            $cartonShipment->delete();
        });
        $this->logEvent('Cartons', 'Carton Shipment', $cartonShipment->id, 'Delete', "{$cartonShipment->code} cancelled (cartons back to Loading)");

        return response()->noContent();
    }

    // --- Shipment helpers

    private function detailRules(bool $creating): array
    {
        return [
            'container_id' => ['sometimes', 'nullable', 'integer', 'exists:containers,id'],
            'customer_id' => ['sometimes', 'nullable', 'integer', 'exists:customers,id'],
            'consignee' => ['sometimes', 'nullable', 'string', 'max:255'],
            'destination' => ['sometimes', 'nullable', 'string', 'max:255'],
            'export_mode' => ['sometimes', 'nullable', Rule::in(['Air', 'Sea', 'Land'])],
            'export_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mode_details' => ['sometimes', 'nullable', 'array'],
            'mode_details.*' => ['nullable', 'string', 'max:255'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    private function details(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'container_id', 'customer_id', 'consignee', 'destination', 'export_mode', 'export_reference', 'mode_details', 'remarks',
        ]));
    }

    /** Locked rows of cartons that are at Loading and in no shipment. */
    private function loadable(array $ids)
    {
        $cartons = BonelessCarton::whereIn('id', $ids)->lockForUpdate()->get();
        if ($cartons->count() !== count($ids)) {
            abort(422, 'Some cartons were not found (deleted?). Refresh and try again.');
        }
        foreach ($cartons as $c) {
            if ($c->location !== 'Loading') {
                abort(409, "{$c->carton_code} is at {$c->location}, not at Loading. Send it to Loading first.");
            }
            if ($c->carton_shipment_id) {
                $code = CartonShipment::withTrashed()->find($c->carton_shipment_id)?->code ?? 'another shipment';
                abort(409, "{$c->carton_code} is already loaded in {$code}.");
            }
        }

        return $cartons;
    }

    private function mustBeLoading(CartonShipment $shipment): void
    {
        if ($shipment->status !== 'Loading') {
            abort(409, "{$shipment->code} was already dispatched (Exported).");
        }
    }

    /** Carton count and net weight always from the cartons themselves. */
    private function recount(CartonShipment $shipment): void
    {
        $q = BonelessCarton::where('carton_shipment_id', $shipment->id);
        $shipment->update([
            'carton_count' => (clone $q)->count(),
            'net_weight' => round((float) (clone $q)->sum('net_weight'), 2),
        ]);
    }

    /** Loading / Shipment permissions: page + action, or the alternative page + action. */
    private function authorizeShipments(Request $request, string $page, string $action, ?array $or = null): void
    {
        $permissions = $request->user()?->role?->permissions;
        if (! is_array($permissions) || ! empty($permissions['fullAccess'])) {
            return;
        }
        if (! empty($permissions['modules']['shipment'][$page][$action])
            || ($or && ! empty($permissions['modules']['shipment'][$or[0]][$or[1]]))) {
            return;
        }
        abort(403, 'Your role does not have permission for this on Loading / Shipment. Ask an administrator.');
    }

    // The screens send the factory's own clock time (like every other
    // date / time in the app), so no "future" check against the server's UTC.
    private function when(?string $value): Carbon
    {
        return $value ? Carbon::parse($value) : now();
    }
}
