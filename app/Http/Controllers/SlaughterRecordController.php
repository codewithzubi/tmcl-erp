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
use App\Support\SlaughterCloseCheck;
use Illuminate\Validation\ValidationException;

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

        return DB::transaction(function () use ($data, $slaughterRecord) {
            // Locked so no animal can be saved while the checklist runs.
            $record = SlaughterRecord::whereKey($slaughterRecord->id)->lockForUpdate()->firstOrFail();
            $status = $data['processing_status'] ?? null;

            // Dec 2026 step 6 — an ended Slaughter ID opens again only through
            // Reopen (password + permission), never through an ordinary save
            // made on an old copy of the record.
            if ($record->processing_status === 'Completed' && $status !== null && $status !== 'Completed') {
                $data['processing_status'] = 'Completed';
                $data['reopened_note'] = true;
            }

            // Ending it: the checklist must pass (whatever app sent it).
            if ($status === 'Completed' && $record->processing_status !== 'Completed') {
                $result = SlaughterCloseCheck::run($record);
                if (! $result['ok']) {
                    throw ValidationException::withMessages([
                        'processing_status' => array_merge(
                            ['Slaughter '.$record->animal_code.' cannot be ended yet:'],
                            SlaughterCloseCheck::blockingLines($result),
                        ),
                    ]);
                }
            }

            // Client list 8-12-2026 point 9 — never rejected twice: a piece
            // already rejected (or rejected and re-weighed with Minus) on the
            // Carcass Weight screen cannot be rejected again here by Tag ID.
            if (! empty($data['rejected_piece_ids'])) {
                $handled = [];
                CarcassWeightRecord::where('slaughter_record_id', $record->id)
                    ->whereNotNull('piece_rejections')
                    ->get(['id', 'carcass_animal_id', 'piece_rejections'])
                    ->each(function (CarcassWeightRecord $c) use (&$handled) {
                        $serial = explode('/', (string) $c->carcass_animal_id)[0];
                        foreach (array_keys((array) $c->piece_rejections) as $code) {
                            $handled["{$serial}/{$code}"] = true;
                        }
                    });
                $twice = [];
                foreach ($data['rejected_piece_ids'] as $tagId) {
                    $parts = explode('/', (string) $tagId);
                    $key = ($parts[0] ?? '').'/'.($parts[1] ?? '');
                    if (isset($handled[$key])) {
                        $twice[$key] = $key;
                    }
                }
                if ($twice) {
                    throw ValidationException::withMessages(['rejected_piece_ids' => [
                        'Already rejected on the Carcass Weight screen, so they cannot be rejected again here: '
                            .implode(', ', $twice).'. Remove them from Adding Rejections.',
                    ]]);
                }
            }

            // Points 12-13 — re-weighed pieces given to another customer /
            // commercial agent (only while the slaughter is still open).
            if (! empty($data['piece_sales'])) {
                if ($record->processing_status === 'Completed') {
                    throw ValidationException::withMessages(['piece_sales' => [
                        "Slaughter {$record->animal_code} is ended — reopen it first to change who a piece is sold to.",
                    ]]);
                }
                $this->applyPieceSales(
                    $record,
                    $data['piece_sales'],
                    array_key_exists('rejected_piece_ids', $data) ? (array) ($data['rejected_piece_ids'] ?? []) : (array) ($record->rejected_piece_ids ?? []),
                    array_key_exists('re_weight_entries', $data) ? (array) ($data['re_weight_entries'] ?? []) : (array) ($record->re_weight_entries ?? []),
                );
            }
            unset($data['piece_sales']);

            $logged = $data;
            if (! empty($data['reopened_note'])) {
                unset($data['reopened_note']);
                $logged['note'] = 'status kept Completed — use Reopen to open an ended slaughter';
                unset($logged['reopened_note']);
            }
            $record->update($data);
            $this->logEvent('Slaughter', 'Slaughter', $record->id, 'Update', json_encode($logged));

            return $record;
        });
    }

    /**
     * Client list 8-12-2026 point 16 — Target Carcass Count for one supplier
     * of this Slaughter ID (empty = no target). Carcass Weight asks before
     * adding animals beyond it. Needs Carcass Weight add or edit.
     */
    public function supplierTarget(Request $request, SlaughterRecord $slaughterRecord)
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'target' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        $permissions = $request->user()?->role?->permissions;
        $page = $permissions['modules']['carcass-weight']['carcass-weight'] ?? [];
        if (is_array($permissions) && empty($permissions['fullAccess']) && empty($page['add']) && empty($page['edit'])) {
            abort(403, 'Your role does not have permission to add or edit carcass weight. Ask an administrator.');
        }

        return DB::transaction(function () use ($slaughterRecord, $data) {
            $record = SlaughterRecord::whereKey($slaughterRecord->id)->lockForUpdate()->firstOrFail();
            if ($record->processing_status === 'Completed') {
                throw ValidationException::withMessages(['target' => [
                    "Slaughter {$record->animal_code} is ended — reopen it first to change a target.",
                ]]);
            }
            $ids = array_map('intval', $record->supplier_ids ?: ($record->supplier_id ? [$record->supplier_id] : []));
            if (! in_array((int) $data['supplier_id'], $ids, true)) {
                throw ValidationException::withMessages(['supplier_id' => [
                    "This supplier is not on Slaughter {$record->animal_code}.",
                ]]);
            }

            $targets = (array) ($record->supplier_carcass_targets ?? []);
            $key = (string) $data['supplier_id'];
            $old = $targets[$key] ?? null;
            if ($data['target'] === null) {
                unset($targets[$key]);
            } else {
                $targets[$key] = (int) $data['target'];
            }
            $record->update(['supplier_carcass_targets' => $targets ?: null]);
            $name = \App\Models\Supplier::find($data['supplier_id'])?->supplier_name ?? $key;
            $this->logEvent('Slaughter', 'Carcass Weight', $record->id, 'Update', json_encode([
                'note' => "Target Carcass Count for {$name} on {$record->animal_code}: ".($old ?? 'none').' → '.($data['target'] ?? 'none'),
            ], JSON_UNESCAPED_UNICODE));

            return $record->fresh();
        });
    }

    /**
     * Client list 8-12-2026 points 5-6 — "+" on Carcass Weight's Change
     * Animal Selection. Adds one option (gender / specie / breed / age /
     * teeth / supplier) to this Slaughter ID; a name not in the list yet is
     * also added to its setup list (Setups page, or the Slaughter option
     * list for age / teeth). A supplier already in Setups is brought in by
     * id. Needs Carcass Weight add or edit; a new Setups entry also needs
     * that Setups page's Add. Same name (any case / spaces) is never added
     * twice. Returns the updated slaughter record plus what was added.
     */
    public function addOption(Request $request, SlaughterRecord $slaughterRecord)
    {
        $data = $request->validate([
            'field' => ['required', Rule::in(['gender', 'specie', 'breed', 'age', 'teeth', 'supplier', 'customer'])],
            'value' => ['required_without_all:supplier_id,customer_id', 'nullable', 'string', 'max:255', 'not_regex:/,/'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
        ], ['value.not_regex' => 'A name cannot contain a comma.']);

        $permissions = $request->user()?->role?->permissions;
        $limited = is_array($permissions) && empty($permissions['fullAccess']);
        $page = $permissions['modules']['carcass-weight']['carcass-weight'] ?? [];
        if ($limited && empty($page['add']) && empty($page['edit'])) {
            abort(403, 'Your role does not have permission to add or edit carcass weight. Ask an administrator.');
        }

        $field = $data['field'];
        $value = isset($data['value']) ? preg_replace('/\s+/', ' ', trim($data['value'])) : null;
        $setupPage = ['gender' => 'gender', 'specie' => 'specie', 'breed' => 'breed', 'supplier' => 'supplier', 'customer' => 'customer'][$field] ?? null;
        $refuseNewSetup = function () use ($limited, $permissions, $setupPage) {
            if ($limited && $setupPage && empty($permissions['modules']['setups'][$setupPage]['add'])) {
                abort(403, 'Your role cannot add a new '.$setupPage.' to Setups. Pick one from the list, or ask an administrator.');
            }
        };

        return DB::transaction(function () use ($slaughterRecord, $field, $value, $data, $refuseNewSetup) {
            $record = SlaughterRecord::whereKey($slaughterRecord->id)->lockForUpdate()->firstOrFail();
            if ($record->processing_status === 'Completed') {
                throw ValidationException::withMessages(['field' => [
                    "Slaughter {$record->animal_code} is ended — reopen it first to add to it.",
                ]]);
            }

            $created = false;
            if ($field === 'customer') {
                // Point 15 — Edit Table Details' Customer lists every customer.
                if (! empty($data['customer_id'])) {
                    $customer = \App\Models\Customer::findOrFail($data['customer_id']);
                } else {
                    $customer = \App\Models\Customer::whereRaw('LOWER(TRIM(customer_name)) = ?', [mb_strtolower($value)])->first();
                    if (! $customer) {
                        $refuseNewSetup();
                        $customer = CustomerController::createByName($value);
                        $created = true;
                    }
                }
                $ids = array_values(array_map('intval', $record->customer_ids ?: ($record->customer_id ? [$record->customer_id] : [])));
                if (! in_array((int) $customer->id, $ids, true)) {
                    $ids[] = (int) $customer->id;
                }
                $changes = ['customer_ids' => $ids];
                if (! $record->customer_id) {
                    $changes['customer_id'] = $ids[0];
                }
                $added = ['id' => (string) $customer->id, 'name' => $customer->customer_name];
            } elseif ($field === 'supplier') {
                if (! empty($data['supplier_id'])) {
                    $supplier = \App\Models\Supplier::findOrFail($data['supplier_id']);
                } else {
                    $supplier = \App\Models\Supplier::whereRaw('LOWER(TRIM(supplier_name)) = ?', [mb_strtolower($value)])->first();
                    if (! $supplier) {
                        $refuseNewSetup();
                        $supplier = SupplierController::createByName($value);
                        $created = true;
                    }
                }
                $ids = array_values(array_map('intval', $record->supplier_ids ?: ($record->supplier_id ? [$record->supplier_id] : [])));
                if (! in_array((int) $supplier->id, $ids, true)) {
                    $ids[] = (int) $supplier->id;
                }
                $changes = ['supplier_ids' => $ids];
                if (! $record->supplier_id) {
                    $changes['supplier_id'] = $ids[0];
                }
                $added = ['id' => (string) $supplier->id, 'name' => $supplier->supplier_name];
            } else {
                if (in_array($field, ['gender', 'specie', 'breed'], true)) {
                    $model = ['gender' => \App\Models\Gender::class, 'specie' => \App\Models\Specie::class, 'breed' => \App\Models\Breed::class][$field];
                    $row = $model::whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($value)])->first();
                    if (! $row) {
                        $refuseNewSetup();
                        $row = $model::create(['name' => $value]);
                        $created = true;
                    }
                    $name = $row->name;
                } else {
                    $definition = \App\Models\CustomFieldDefinition::where('module', 'Slaughter')->where('field_key', $field)->lockForUpdate()->first();
                    $defaults = $field === 'age'
                        ? ['Under 1 Year', '1-2 Years', '2-3 Years', '3+ Years']
                        : ['0 Teeth (Milk Teeth)', '2 Teeth', '4 Teeth', '6 Teeth', '8 Teeth (Full Mouth)'];
                    $options = $definition ? array_values((array) $definition->options) : $defaults;
                    $name = collect($options)->first(fn ($o) => mb_strtolower(trim((string) $o)) === mb_strtolower($value));
                    if ($name === null) {
                        $name = $value;
                        $options[] = $value;
                        $created = true;
                        if ($definition) {
                            $definition->update(['options' => $options]);
                        } else {
                            \App\Models\CustomFieldDefinition::create([
                                'module' => 'Slaughter', 'field_key' => $field, 'label' => ucfirst($field),
                                'field_type' => 'select', 'options' => $options, 'required' => false,
                                'sort_order' => 0, 'status' => 'Active',
                            ]);
                        }
                    }
                }
                $values = array_values(array_filter(array_map('trim', explode(',', (string) $record->{$field})), 'strlen'));
                if (! collect($values)->contains(fn ($v) => mb_strtolower($v) === mb_strtolower($name))) {
                    $values[] = $name;
                }
                $changes = [$field => implode(', ', $values)];
                $added = ['name' => $name];
            }

            $record->update($changes);
            $label = ucfirst($field).' "'.$added['name'].'"';
            $this->logEvent('Slaughter', 'Carcass Weight', $record->id, 'Update', json_encode([
                'note' => $label.($created ? (in_array($field, ['age', 'teeth'], true) ? ' (new — also added to the Slaughter list)' : ' (new — also added to Setups)') : '').' added to '.$record->animal_code.' from Carcass Weight',
            ] + $changes));

            return ['record' => $record->fresh(), 'added' => $added + ['created' => $created]];
        });
    }

    /**
     * Points 12-13 — a piece that was rejected and then re-weighed (Minus on
     * the Carcass Weight screen, or Re-Weighting on End Slaughter) can be
     * sold to another customer and/or commercial agent. The customer goes
     * into the animal's piece_customers, which every screen, report and
     * Tag ID reads, so the piece shows the new customer everywhere. No
     * customer chosen = it stays with the one from Carcass Weight.
     */
    private function applyPieceSales(SlaughterRecord $record, array $sales, array $rejectedIds, array $reWeights): void
    {
        $key = fn ($tagId) => implode('/', array_slice(explode('/', (string) $tagId), 0, 2));
        $rejected = array_flip(array_map($key, $rejectedIds));
        $endReweighed = [];
        foreach ($reWeights as $entry) {
            $k = $key($entry['tag_id'] ?? '');
            if (isset($rejected[$k])) {
                $endReweighed[$k] = true;
            }
        }

        $animals = CarcassWeightRecord::where('slaughter_record_id', $record->id)->lockForUpdate()->get()
            ->keyBy(fn (CarcassWeightRecord $c) => explode('/', (string) $c->carcass_animal_id)[0]);
        $errors = [];
        $changes = [];   // record id => [piece_customers, piece_sales, log lines]
        foreach ($sales as $sale) {
            [$serial, $code] = array_pad(explode('/', (string) $sale['tag_id']), 2, '');
            $animal = $animals->get($serial);
            if (! $animal || ! in_array($code, $animal->lockedPieceCodes(), true)) {
                $errors[] = "Piece {$serial}/{$code} is not in Slaughter {$record->animal_code}.";
                continue;
            }
            $own = $animal->piece_rejections[$code]['status'] ?? null;
            if ($own !== 'reweighed' && ! ($own === null && isset($endReweighed["{$serial}/{$code}"]))) {
                $errors[] = "Piece {$serial}/{$code} is not a re-weighed piece — only a rejected piece that was re-weighed can be given to another customer.";
                continue;
            }

            $state = $changes[$animal->id] ?? [
                'customers' => (array) ($animal->piece_customers ?? []),
                'sales' => (array) ($animal->piece_sales ?? []),
                'log' => [],
            ];
            $current = $state['customers'][$code] ?? $animal->customer_id;
            $old = $state['sales'][$code] ?? null;
            $from = $old['from_customer_id'] ?? $current;
            $customer = ! empty($sale['customer_id']) ? (int) $sale['customer_id'] : ($current !== null ? (int) $current : null);
            $agent = trim((string) ($sale['agent'] ?? '')) ?: null;
            if ((string) $customer === (string) $current && $agent === ($old['agent'] ?? null)) {
                continue; // nothing new for this piece
            }

            if ($customer !== null) {
                $state['customers'][$code] = $customer;
            }
            if ((string) $customer === (string) $from && $agent === null) {
                unset($state['sales'][$code]); // back to its first customer: no sale any more
            } else {
                $state['sales'][$code] = [
                    'customer_id' => $customer,
                    'agent' => $agent,
                    'from_customer_id' => $from !== null ? (int) $from : null,
                    'at' => now()->toIso8601String(),
                    'by' => auth()->user()?->name,
                ];
            }
            $state['log'][] = [
                'piece' => $code,
                'event' => 'Sold (re-weighed piece)',
                'old_customer_id' => $current !== null ? (int) $current : null,
                'new_customer_id' => $customer,
                'old_agent' => $old['agent'] ?? null,
                'new_agent' => $agent,
            ];
            $changes[$animal->id] = $state;
        }

        if ($errors) {
            throw ValidationException::withMessages(['piece_sales' => $errors]);
        }

        foreach ($changes as $id => $state) {
            $animal = $animals->first(fn (CarcassWeightRecord $c) => $c->id === $id);
            $animal->forceFill([
                'piece_customers' => $state['customers'] ?: null,
                'piece_sales' => $state['sales'] ?: null,
            ])->save();
            foreach ($state['log'] as $line) {
                $this->logEvent('Carcass Weight', 'Carcass Piece', $animal->id, 'Update', json_encode(
                    ['animal' => $animal->carcass_animal_id, 'slaughter' => $record->animal_code] + $line,
                ));
            }
        }
    }

    // Dec 2026 step 6 — the End Slaughter checklist, shown before ending.
    public function closeCheck(SlaughterRecord $slaughterRecord)
    {
        return response()->json(SlaughterCloseCheck::run($slaughterRecord));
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
            // Client list 8-12-2026 point 7 — the supplier takes this offal back (no buyer).
            'offal_entries.*.returned_to_supplier' => ['nullable', 'boolean'],
            'rejected_piece_ids' => ['nullable', 'array'],
            'rejected_piece_ids.*' => ['string', 'max:255'],
            'supplier_rejection_recoveries' => ['nullable', 'array'],
            're_weight_entries' => ['nullable', 'array'],
            're_weight_entries.*.tag_id' => ['nullable', 'string', 'max:255'],
            're_weight_entries.*.original_weight' => ['nullable', 'numeric', 'min:0'],
            're_weight_entries.*.new_weight' => ['nullable', 'numeric', 'min:0'],
            // Points 12-13 — sent with End Slaughter: who a re-weighed piece
            // is sold to. Not a column; applied to the carcass records.
            'piece_sales' => ['nullable', 'array', 'max:2000'],
            'piece_sales.*.tag_id' => ['required', 'string', 'max:255'],
            'piece_sales.*.customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'piece_sales.*.agent' => ['nullable', 'string', 'max:255'],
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
