<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesWithCredentials;
use App\Http\Controllers\Concerns\LogsEvents;
use App\Models\BonelessBatch;
use App\Models\BonelessCarton;
use App\Models\Container;
use App\Models\MeatTransferEntry;
use App\Models\SlaughterRecord;
use App\Support\Numbering;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// 15 Dec 2026 — Further Processing PDF, Boneless. A Boneless ID (B-01 …)
// takes meat from a container (input weight) and makes cartons: gross from
// the scale (typed on the web), tare, net = gross − tare. A locked carton's
// weight changes only after an authorised Unlock (email + password +
// reason); every weight it ever had stays in weight_history.
class BonelessBatchController extends Controller
{
    use AuthorizesWithCredentials, LogsEvents;

    /** Roles permission (Boneless Processing page, "Other") to unlock a locked carton. */
    public const UNLOCK_PERMISSION = 'unlock-carton';

    private const MODULE = 'Boneless';

    public function index(Request $request)
    {
        $request->validate(['group' => ['nullable', Rule::in(array_keys(BonelessBatch::GROUPS))]]);

        return BonelessBatch::with('cartons')
            ->when($request->filled('group'), fn ($q) => $q->whereIn('department', BonelessBatch::GROUPS[$request->group]['departments']))
            ->orderByDesc('boneless_date')->orderByDesc('serial')->get();
    }

    // --- Each screen's own Roles permission (Boneless, Boti, MAP, Vacuum / Frozen Carcass)

    private function allowed(Request $request, array $group, string $action): bool
    {
        $permissions = $request->user()?->role?->permissions;
        if (! is_array($permissions) || ! empty($permissions['fullAccess'])) {
            return true;
        }
        [$module, $page] = $group['permission'];

        return ! empty($permissions['modules'][$module][$page][$action]);
    }

    private function authorizeGroup(Request $request, string $department, string $action): array
    {
        $group = BonelessBatch::GROUPS[BonelessBatch::groupOf($department)];
        if (! $this->allowed($request, $group, $action)) {
            abort(403, 'Your role does not have permission to '.['add' => 'add', 'edit' => 'change', 'delete' => 'delete'][$action].' this. Ask an administrator.');
        }

        return $group;
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        $group = $this->authorizeGroup($request, $data['department'], 'add');
        if (! $group['cut_type']) {
            $data['cut_type'] = null;
        }
        $batch = DB::transaction(function () use ($data, $request, $group) {
            $n = Numbering::next($group['series']);

            return BonelessBatch::create($data + [
                'serial' => $n,
                'code' => $group['prefix'].str_pad((string) $n, 2, '0', STR_PAD_LEFT),
                'created_by' => $request->user()?->name,
            ]);
        });
        $this->logEvent(self::MODULE, 'Boneless ID', $batch->id, 'Create', "{$batch->code} — {$batch->department}");

        return response()->json($batch->load('cartons'), 201);
    }

    public function update(Request $request, BonelessBatch $bonelessBatch)
    {
        $data = $this->validated($request, $bonelessBatch);
        $group = $this->authorizeGroup($request, $bonelessBatch->department, 'edit');
        if (isset($data['department']) && BonelessBatch::groupOf($data['department']) !== BonelessBatch::groupOf($bonelessBatch->department)) {
            throw ValidationException::withMessages(['department' => ["{$bonelessBatch->code} can only move between ".implode(' / ', $group['departments']).'.']]);
        }
        if (! $group['cut_type']) {
            unset($data['cut_type']);
        }
        $oldCut = $bonelessBatch->cut_type;
        $before = $bonelessBatch->getAttributes();

        DB::transaction(function () use ($bonelessBatch, $data, $oldCut) {
            $bonelessBatch->update($data);
            // A new Cut Type goes onto the cartons that had the old one (their tags follow).
            if ($bonelessBatch->wasChanged('cut_type')) {
                $bonelessBatch->cartons()->get()
                    ->filter(fn (BonelessCarton $c) => $c->cut_type === $oldCut || $c->cut_type === null)
                    ->each(fn (BonelessCarton $c) => $c->update(['cut_type' => $bonelessBatch->cut_type]));
            }
        });

        // Audit: every changed field, old → new.
        $show = fn ($v) => $v === null || $v === '' ? '—' : (is_array($v) ? implode(',', $v) : (string) $v);
        $parts = [];
        foreach (array_diff(array_keys($bonelessBatch->getChanges()), ['updated_at']) as $field) {
            $old = $before[$field] ?? null;
            $new = $bonelessBatch->getAttributes()[$field] ?? null;
            if (in_array($field, ['slaughter_record_ids'], true)) {
                $old = is_string($old) ? json_decode($old, true) : $old;
                $new = is_string($new) ? json_decode($new, true) : $new;
            }
            $parts[] = str_replace('_', ' ', $field).': '.$show($old).' → '.$show($new);
        }
        if ($parts !== []) {
            $this->logEvent(self::MODULE, 'Boneless ID', $bonelessBatch->id, 'Update', "{$bonelessBatch->code}: ".implode('; ', $parts));
        }

        return $bonelessBatch->load('cartons');
    }

    public function destroy(Request $request, BonelessBatch $bonelessBatch)
    {
        $this->authorizeGroup($request, $bonelessBatch->department, 'delete');
        if ($bonelessBatch->cartons()->where('location', '!=', 'Boneless')->exists()) {
            abort(409, "{$bonelessBatch->code} has cartons that were sent on (storage / loading). It cannot be deleted.");
        }
        if ($bonelessBatch->cartons()->where('locked', true)->exists()) {
            abort(409, "{$bonelessBatch->code} has locked cartons. Unlock and delete them first.");
        }
        DB::transaction(function () use ($bonelessBatch) {
            $bonelessBatch->cartons()->get()->each->delete();
            $bonelessBatch->delete();
        });
        $this->logEvent(self::MODULE, 'Boneless ID', $bonelessBatch->id, 'Delete', $bonelessBatch->code);

        return response()->noContent();
    }

    // --- Cartons

    public function addCarton(Request $request, BonelessBatch $bonelessBatch)
    {
        $group = $this->authorizeGroup($request, $bonelessBatch->department, 'add');
        $data = $this->weightRules($request, true);
        if (! $group['cut_type']) {
            $data['cut_type'] = null;
        }
        $carton = DB::transaction(function () use ($bonelessBatch, $data, $request) {
            $serial = Numbering::scoped(
                'boneless_carton',
                $bonelessBatch->id,
                fn (int $lo, int $hi) => (int) BonelessCarton::withTrashed()->where('boneless_batch_id', $bonelessBatch->id)
                    ->whereBetween('serial', [$lo, $hi])->max('serial'),
                fn (int $n) => BonelessCarton::withTrashed()->where('boneless_batch_id', $bonelessBatch->id)->where('serial', $n)->exists(),
            );
            $net = round($data['gross_weight'] - $data['tare_weight'], 2);
            $who = $request->user()?->name;

            return BonelessCarton::create([
                'boneless_batch_id' => $bonelessBatch->id,
                'serial' => $serial,
                'carton_code' => $bonelessBatch->code.'-'.str_pad((string) $serial, 3, '0', STR_PAD_LEFT),
                'cut_type' => $data['cut_type'] ?? $bonelessBatch->cut_type,
                'gross_weight' => $data['gross_weight'],
                'tare_weight' => $data['tare_weight'],
                'net_weight' => $net,
                'weight_source' => $data['weight_source'] ?? 'Typed',
                'scale_id' => $data['scale_id'] ?? null,
                'weighed_at' => now(),
                'weighed_by' => $who,
                'locked' => (bool) ($data['lock'] ?? false),
                'locked_at' => ! empty($data['lock']) ? now() : null,
                'locked_by' => ! empty($data['lock']) ? $who : null,
                'weight_history' => [[
                    'at' => now()->toIso8601ZuluString(), 'by' => $who, 'action' => 'Weighed',
                    'gross' => $data['gross_weight'], 'tare' => $data['tare_weight'], 'net' => $net,
                    'source' => $data['weight_source'] ?? 'Typed',
                ]],
            ]);
        });
        $this->logEvent(self::MODULE, 'Carton', $carton->id, 'Create',
            "{$carton->carton_code}: gross {$carton->gross_weight} − tare {$carton->tare_weight} = net {$carton->net_weight} kg ({$carton->weight_source})");

        return response()->json($carton, 201);
    }

    public function updateCarton(Request $request, BonelessCarton $bonelessCarton)
    {
        $group = $this->authorizeGroup($request, (string) $bonelessCarton->batch?->department, 'edit');
        $data = $this->weightRules($request, false);
        if (! $group['cut_type']) {
            unset($data['cut_type']);
        }
        $weightChange = array_intersect_key($data, array_flip(['gross_weight', 'tare_weight']));
        if ($weightChange !== [] && $bonelessCarton->locked) {
            abort(409, "{$bonelessCarton->carton_code} is locked. Unlock it to change its weight.");
        }

        $gross = (float) ($data['gross_weight'] ?? $bonelessCarton->gross_weight);
        $tare = (float) ($data['tare_weight'] ?? $bonelessCarton->tare_weight);
        if ($gross - $tare <= 0) {
            throw ValidationException::withMessages(['gross_weight' => ['Gross weight must be more than the tare weight.']]);
        }
        $changes = [];
        if (array_key_exists('cut_type', $data)) {
            $changes['cut_type'] = $data['cut_type'];
        }
        if ($weightChange !== []) {
            $net = round($gross - $tare, 2);
            $changes += ['gross_weight' => $gross, 'tare_weight' => $tare, 'net_weight' => $net,
                'weight_source' => $data['weight_source'] ?? 'Typed', 'scale_id' => $data['scale_id'] ?? null];
            $history = $bonelessCarton->weight_history ?? [];
            $history[] = ['at' => now()->toIso8601ZuluString(), 'by' => $request->user()?->name, 'action' => 'Changed',
                'gross' => $gross, 'tare' => $tare, 'net' => $net, 'source' => $changes['weight_source']];
            $changes['weight_history'] = $history;
        }
        if (! empty($data['lock']) && ! $bonelessCarton->locked) {
            $changes += ['locked' => true, 'locked_at' => now(), 'locked_by' => $request->user()?->name];
        }
        $old = $bonelessCarton->only(['gross_weight', 'tare_weight', 'net_weight', 'cut_type']);
        $bonelessCarton->update($changes);

        $parts = [];
        if ($bonelessCarton->wasChanged('net_weight') || $bonelessCarton->wasChanged('tare_weight') || $bonelessCarton->wasChanged('gross_weight')) {
            $parts[] = "net {$old['net_weight']} → {$bonelessCarton->net_weight} kg (gross {$bonelessCarton->gross_weight}, tare {$bonelessCarton->tare_weight})";
        }
        if ($bonelessCarton->wasChanged('cut_type')) {
            $parts[] = "cut type {$old['cut_type']} → {$bonelessCarton->cut_type}";
        }
        if ($bonelessCarton->wasChanged('locked')) {
            $parts[] = 'locked';
        }
        if ($parts !== []) {
            $this->logEvent(self::MODULE, 'Carton', $bonelessCarton->id, 'Update', "{$bonelessCarton->carton_code}: ".implode('; ', $parts));
        }

        return $bonelessCarton;
    }

    public function lockCarton(Request $request, BonelessCarton $bonelessCarton)
    {
        $this->authorizeGroup($request, (string) $bonelessCarton->batch?->department, 'edit');
        if (! $bonelessCarton->locked) {
            $bonelessCarton->update(['locked' => true, 'locked_at' => now(), 'locked_by' => $request->user()?->name]);
            $this->logEvent(self::MODULE, 'Carton', $bonelessCarton->id, 'Update', "{$bonelessCarton->carton_code}: locked at {$bonelessCarton->net_weight} kg");
        }

        return $bonelessCarton;
    }

    public function unlockCarton(Request $request, BonelessCarton $bonelessCarton)
    {
        [$module, $page] = BonelessBatch::GROUPS[BonelessBatch::groupOf((string) $bonelessCarton->batch?->department)]['permission'];
        $authorizer = $this->authorizeWithCredentials($request, $module, $page, self::UNLOCK_PERMISSION);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        if (in_array($bonelessCarton->location, ['Loading', 'Exported'], true)) {
            abort(409, "{$bonelessCarton->carton_code} is at {$bonelessCarton->location}. Its weight can no longer change.");
        }
        if ($bonelessCarton->locked) {
            $history = $bonelessCarton->weight_history ?? [];
            $history[] = ['at' => now()->toIso8601ZuluString(), 'by' => $authorizer->name, 'action' => 'Unlocked',
                'gross' => (float) $bonelessCarton->gross_weight, 'tare' => (float) $bonelessCarton->tare_weight,
                'net' => (float) $bonelessCarton->net_weight, 'reason' => $data['reason']];
            $bonelessCarton->update(['locked' => false, 'locked_at' => null, 'locked_by' => null, 'weight_history' => $history]);
            $this->logEvent(self::MODULE, 'Carton', $bonelessCarton->id, 'Update',
                "{$bonelessCarton->carton_code}: unlocked by {$authorizer->name} — {$data['reason']}", $authorizer);
        }

        return $bonelessCarton;
    }

    public function destroyCarton(Request $request, BonelessCarton $bonelessCarton)
    {
        $this->authorizeGroup($request, (string) $bonelessCarton->batch?->department, 'delete');
        if ($bonelessCarton->location !== 'Boneless') {
            abort(409, "{$bonelessCarton->carton_code} is at {$bonelessCarton->location}. It cannot be deleted.");
        }
        if ($bonelessCarton->locked) {
            abort(409, "{$bonelessCarton->carton_code} is locked. Unlock it first.");
        }
        $this->logEvent(self::MODULE, 'Carton', $bonelessCarton->id, 'Delete', "{$bonelessCarton->carton_code} ({$bonelessCarton->net_weight} kg)");
        $bonelessCarton->delete();

        return response()->noContent();
    }

    // --- Rules

    private function validated(Request $request, ?BonelessBatch $batch): array
    {
        $creating = $batch === null;
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'department' => [$req, Rule::in(BonelessBatch::DEPARTMENTS)],
            'boneless_date' => [$req, 'date'],
            'container_id' => [$req, 'integer', 'exists:containers,id'],
            'customer_id' => ['sometimes', 'nullable', 'exists:customers,id'],
            'consignee' => ['sometimes', 'nullable', 'string', 'max:255'],
            'destination' => ['sometimes', 'nullable', 'string', 'max:255'],
            'product_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'cut_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'slaughter_record_ids' => ['sometimes', 'nullable', 'array'],
            'slaughter_record_ids.*' => ['integer', 'exists:slaughter_records,id'],
            'slaughter_date' => ['sometimes', 'nullable', 'date'],
            'supplier_names' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'input_weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'default_tare' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'tag_template' => ['sometimes', 'nullable', 'string', 'max:50'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $containerId = (int) ($data['container_id'] ?? $batch?->container_id);
        $container = Container::find($containerId);
        if (array_key_exists('container_id', $data) && (int) $data['container_id'] !== (int) $batch?->container_id
            && $container?->effectiveStatus() === 'Exported') {
            throw ValidationException::withMessages(['container_id' => ["{$container->name} is Exported. Pick a Pending or Processing container."]]);
        }

        // The Slaughter date follows the chosen Slaughter IDs when not given.
        if (! empty($data['slaughter_record_ids']) && empty($data['slaughter_date'])) {
            $data['slaughter_date'] = SlaughterRecord::whereIn('id', $data['slaughter_record_ids'])->min('slaughter_date');
        }

        // Input weight: no more than this screen's departments put into the
        // container (Meat Transfer), less what its other IDs already took.
        if (array_key_exists('input_weight', $data) || array_key_exists('container_id', $data)) {
            $group = BonelessBatch::groupOf((string) ($data['department'] ?? $batch?->department));
            $title = $group === 'boneless' ? 'Boneless' : BonelessBatch::GROUPS[$group]['departments'][0];
            $input = (float) ($data['input_weight'] ?? $batch?->input_weight ?? 0);
            $inContainer = (float) MeatTransferEntry::where('container_id', $containerId)
                ->whereIn('transfer_department', BonelessBatch::sourceDepartments($group))->sum('quantity');
            $usedByOthers = (float) BonelessBatch::where('container_id', $containerId)
                ->whereIn('department', BonelessBatch::GROUPS[$group]['departments'])
                ->when($batch, fn ($q) => $q->where('id', '!=', $batch->id))->sum('input_weight');
            $left = round($inContainer - $usedByOthers, 2);
            if ($input - $left > 0.01) {
                throw ValidationException::withMessages(['input_weight' => [
                    sprintf('Only %.2f kg of %s is left for %s (%.2f kg sent to %s in it, %.2f kg on other IDs).',
                        max(0, $left), $container?->name ?? 'this container', $title, $inContainer, $title, $usedByOthers),
                ]]);
            }
        }

        return $data;
    }

    private function weightRules(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'gross_weight' => [$creating ? 'required' : 'sometimes', 'numeric', 'gt:0', 'max:9999'],
            'tare_weight' => [$creating ? 'required' : 'sometimes', 'numeric', 'min:0', 'max:100'],
            'cut_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'weight_source' => ['sometimes', Rule::in(['Scale', 'Typed'])],
            'scale_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'lock' => ['sometimes', 'boolean'],
        ]);
        if ($creating && $data['gross_weight'] - $data['tare_weight'] <= 0) {
            throw ValidationException::withMessages(['gross_weight' => ['Gross weight must be more than the tare weight.']]);
        }

        return $data;
    }
}
