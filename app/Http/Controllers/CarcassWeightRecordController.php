<?php

namespace App\Http\Controllers;

use App\Support\Sync\HubGuard;
use App\Http\Controllers\Concerns\AuthorizesWithCredentials;
use App\Http\Controllers\Concerns\LogsEvents;
use App\Models\CaptureEvidence;
use App\Models\CarcassWeightRecord;
use App\Models\SlaughterRecord;
use App\Models\EventLog;
use App\Models\User;
use App\Support\CarcassDataCheck;
use App\Support\Notify;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CarcassWeightRecordController extends Controller
{
    use AuthorizesWithCredentials;
    use LogsEvents;

    /** A piece lighter than this cannot be locked: the scale had only the hook on it. */
    public const MIN_LOCKED_PIECE_KG = 2.0;

    /** Weights are kept to 2 decimals; anything closer than this is the same weight. */
    private const SAME_WEIGHT = 0.011;

    /** Roles permission that may open a locked piece again (Roles > Carcass Weight). */
    public const UNLOCK_PERMISSION = 'unlock-locked-weight';

    /** Roles permission that may bring a deleted animal back (Roles > Carcass Weight). */
    public const RESTORE_PERMISSION = 'restore-deleted-weight';

    /** Roles permission that may correct a locked piece's weight directly (Roles > Carcass Weight). */
    public const EDIT_LOCKED_PERMISSION = 'edit-locked-weight';

    /** Roles permission that may reject a locked piece, trim it (Minus) and undo a rejection. */
    public const REJECT_PERMISSION = 'reject-piece';

    // Dec 2026 step 6 — once its Slaughter ID is ended these can no longer
    // change (Reopen first). Chiller/freezer/transfer fields still can.
    private const WEIGHING_FIELDS = [
        'slaughter_record_id', 'carcass_animal_id', 'hanging_weight', 'final_carcass_weight',
        'left_hind_quarter', 'right_hind_quarter', 'left_fore_quarter', 'right_fore_quarter',
        'hook_weight', 'piece_hook_weights', 'piece_weight_locks', 'cut_type', 'manual_override',
        'in_progress', 'supervisor_approval',
    ];

    public function index(Request $request)
    {
        // 12 Dec 2026 — no copy of the Slaughter record inside every animal
        // any more (no app reads it; it doubled the size of this list).
        // 15 Dec 2026 — ?ids=1,2,3 gives only those animals: the apps keep
        // the list on the PC and ask only for the ones the manifest says changed.
        $ids = $request->filled('ids')
            ? array_slice(array_values(array_filter(array_map('intval', explode(',', (string) $request->query('ids'))))), 0, self::MAX_IDS_PER_READ)
            : null;

        return CarcassWeightRecord::query()
            ->when($request->filled('slaughter_record_id'), fn ($q) => $q->where('slaughter_record_id', $request->slaughter_record_id))
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->latest()
            ->orderByDesc('id')
            ->get();
    }

    private const MAX_IDS_PER_READ = 500;

    /**
     * 15 Dec 2026 — a small "what is there now" list: every animal's id and a
     * fingerprint of ALL its columns (so any change at all, by the app, sync
     * or by hand, gives a new fingerprint). The apps compare it with the copy
     * they keep and download only new / changed animals instead of all of
     * them (the full list is over 4 MB). Same order and same rows as index().
     */
    public function manifest()
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return response()->json(['message' => 'Not available on this database.'], 404);
        }

        $model = new CarcassWeightRecord;
        $table = $model->getTable();
        $columnNames = Schema::getColumnListing($table);
        // Changes when the list's shape changes (a new column, other casts or
        // hidden fields): the apps then drop their copy and load it fresh.
        $format = substr(md5(json_encode([$columnNames, $model->getCasts(), $model->getHidden(), $model->getAppends()])), 0, 12);
        $columns = array_map(
            fn ($c) => 'IFNULL(`'.str_replace('`', '', $c).'`, \'~\')',
            $columnNames
        );
        $rows = CarcassWeightRecord::query()
            ->latest()
            ->orderByDesc('id')
            ->toBase()
            ->select('id')
            ->selectRaw('CRC32(CONCAT_WS(\'|\', '.implode(', ', $columns).')) as h')
            ->get();

        return response()->json([
            'format' => $format,
            'ids' => $rows->map(fn ($r) => (int) $r->id)->values(),
            'h' => $rows->map(fn ($r) => (int) $r->h)->values(),
        ]);
    }

    // Dec 2026 — one animal is never saved twice:
    // 1. The desktop app (1.0.4+) sends a fixed client_uuid per animal. The
    //    same save arriving again (slow server, retry) updates that record.
    // 2. Older apps send no client_uuid: a second save of the same animal
    //    (same Slaughter ID + serial number) updates the first record instead
    //    of adding a new one — this is what made 12 records for animal 61.
    // 3. A new app sending a different animal with a serial already in use
    //    is refused (two laptops on one Slaughter ID).
    public function store(Request $request)
    {
        $data = $request->validate($this->rules() + [
            'client_uuid' => ['nullable', 'string', 'max:64'],
        ]);
        unset($data['version']);
        $data = $this->applyQuarterSplit($data);

        return DB::transaction(function () use ($data) {
            // One save at a time per Slaughter ID, so two copies of the same
            // save can never both miss each other and add two records.
            SlaughterRecord::whereKey($data['slaughter_record_id'])->lockForUpdate()->first();

            $uuid = $data['client_uuid'] ?? null;
            if ($uuid) {
                $known = CarcassWeightRecord::withoutGlobalScope(CarcassWeightRecord::NOT_DELETED)
                    ->where('client_uuid', $uuid)->first();
                if ($known && $known->deleted_at) {
                    abort(409, 'Animal '.CarcassWeightRecord::serialOf($known->carcass_animal_id)
                        .' was deleted on '.$known->deleted_at->format('d M Y H:i').' — it was not saved again. Refresh the list.');
                }
                if ($known) {
                    // The app never got this record's version back: it is the
                    // first one (1). Changed elsewhere since -> refused below.
                    return response()->json($this->applyUpdate($known, $data, 'sent again — same animal, no second record', 1));
                }
            }

            $serial = CarcassWeightRecord::serialOf($data['carcass_animal_id'] ?? null);
            if ($serial !== '') {
                $same = CarcassWeightRecord::where('slaughter_record_id', $data['slaughter_record_id'])
                    ->where(fn ($q) => $q->where('carcass_animal_id', $serial)->orWhere('carcass_animal_id', 'like', $serial.'/%'))
                    ->orderBy('id')
                    ->first();
                if ($same && ! $uuid) {
                    return response()->json($this->applyUpdate($same, $data, 'sent again by an older app — same animal, no second record'));
                }
                if ($same) {
                    abort(409, "Animal {$serial} already has a record on this Slaughter ID (saved on another PC?). Refresh the list and check the serial number.");
                }
            }

            $this->refuseIfClosed((int) $data['slaughter_record_id'], 'no animal can be added');
            if ($errors = $this->pieceRuleErrors(null, $data)) {
                throw ValidationException::withMessages(['piece_weight_locks' => $errors]);
            }

            $record = CarcassWeightRecord::create($data);
            CaptureEvidence::linkToRecord($record);
            $this->logEvent('Carcass Weight', 'Carcass Weight', $record->id, 'Create', $this->json($data));
            $this->logPieceLocks($record, [], $record->lockedPieceCodes());

            return response()->json($record->fresh(), 201);
        });
    }

    // 15 Dec 2026 — web only: an animal missing from an old weighing session
    // is added by hand. The person types their own email + password and a
    // reason; their role must have "Edit Locked Weight". The animal is saved
    // at once with EMPTY pieces (no weight, nothing locked); each piece is
    // then written with Edit (typed by hand, logged). Allowed on the online
    // hub too; it reaches the factory through the normal sync.
    public function storeSigned(Request $request)
    {
        $authorizer = $this->authorizeWithCredentials($request, 'carcass-weight', 'carcass-weight', self::EDIT_LOCKED_PERMISSION);
        $reason = trim($request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason']);
        $request->merge([
            'hanging_weight' => 0, 'final_carcass_weight' => 0,
            'left_hind_quarter' => 0, 'right_hind_quarter' => 0, 'left_fore_quarter' => 0, 'right_fore_quarter' => 0,
            'piece_weight_locks' => null, 'piece_hook_weights' => null, 'piece_photos' => null, 'photo_path' => null,
            'locked' => false, 'photo_locked' => false, 'manual_override' => true, 'scale_id' => 'Typed by hand (web)',
        ]);

        $response = HubGuard::allowCorrection(fn () => $this->store($request));
        $id = $response->getData(true)['id'] ?? null;
        if ($id && $response->getStatusCode() === 201) {
            $this->logEvent('Carcass Weight', 'Carcass Weight', (int) $id, 'Create', $this->json([
                'event' => 'Animal added by hand on the web (empty pieces)',
                'animal' => $request->input('carcass_animal_id'),
                'reason' => $reason,
                'added_by' => $authorizer->name.' ('.$authorizer->email.')',
            ]), $authorizer);
        }

        return $response;
    }

    public function show(CarcassWeightRecord $carcassWeightRecord)
    {
        return $carcassWeightRecord->load('slaughterRecord');
    }

    // Dec 2026 — a locked piece can no longer be changed or unlocked by an
    // ordinary save (a hook-weight change on 3 Dec moved 12 locked animals).
    // Only unlockPiece() opens it, for a user whose role allows it.
    public function update(Request $request, CarcassWeightRecord $carcassWeightRecord)
    {
        $data = $request->validate($this->rules($carcassWeightRecord->id));
        $data = $this->applyQuarterSplit($data);
        // Dec 2026 step 7 — the version the app's copy had. Missing = an older
        // app (1.0.3): still taken for now, written in the log.
        $expected = isset($data['version']) ? (int) $data['version'] : null;
        unset($data['version']);

        return DB::transaction(fn () => $this->applyUpdate(
            CarcassWeightRecord::whereKey($carcassWeightRecord->id)->lockForUpdate()->firstOrFail(),
            $data,
            $expected === null ? 'older app — no version check' : null,
            $expected,
        ));
    }

    // Dec 2026 — deleting only hides the animal (deleted_at), with who, when
    // and why; the full record goes into the Event Log first. The person
    // deleting types their own email + password and a reason on the spot, and
    // their role must allow Delete on Carcass Weight.
    public function destroy(Request $request, CarcassWeightRecord $carcassWeightRecord)
    {
        [$authorizer, $reason] = $this->authorizeDelete($request);
        DB::transaction(fn () => $this->softDelete($carcassWeightRecord, $authorizer, $reason));

        return response()->noContent();
    }

    // Several animals at once (a whole Slaughter ID, ticked Slaughter IDs,
    // animals removed from the weighing form): one password, one reason.
    public function bulkDestroy(Request $request)
    {
        [$authorizer, $reason] = $this->authorizeDelete($request);
        $ids = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:2000'],
            'ids.*' => ['integer'],
        ])['ids'];
        // Dec 2026 plan step 2 — the old-data cleanup from Data Check may take
        // a duplicate or an empty record out of an ended slaughter too
        // (only those; anything else there still needs Reopen first).
        $cleanup = $request->boolean('data_check')
            ? collect(CarcassDataCheck::run()['problems'])
                ->whereIn('type', [CarcassDataCheck::DUPLICATE, CarcassDataCheck::EMPTY_RECORD])
                ->filter(fn (array $p) => $p['suggest'] !== 'keep')
                ->pluck('record_id')->all()
            : [];

        $deleted = DB::transaction(function () use ($ids, $authorizer, $reason, $cleanup) {
            $records = CarcassWeightRecord::whereIn('id', $ids)->lockForUpdate()->get();
            foreach ($records as $record) {
                $this->softDelete($record, $authorizer, $reason, in_array($record->id, $cleanup, true));
            }

            return $records->pluck('id')->all();
        });

        return response()->json(['deleted' => $deleted]);
    }

    // Deleted animals, newest first — for the "Deleted Carcass Records" list.
    // Only for a user whose role may restore them.
    public function deleted(Request $request)
    {
        $user = $request->user()->loadMissing('role');
        $permissions = $user->role?->permissions;
        $allowed = ! $permissions || ! empty($permissions['fullAccess'])
            || ! empty($permissions['modules']['carcass-weight']['carcass-weight']['custom'][self::RESTORE_PERMISSION]);
        abort_unless($allowed, 403, 'You do not have permission to see deleted carcass records.');

        $records = CarcassWeightRecord::withoutGlobalScope(CarcassWeightRecord::NOT_DELETED)
            ->with('slaughterRecord')
            ->whereNotNull('deleted_at')
            ->orderByDesc('deleted_at')
            ->limit(2000)
            ->get();
        $names = User::whereIn('id', $records->pluck('deleted_by')->filter()->unique())->pluck('name', 'id');

        return $records->map(fn (CarcassWeightRecord $r) => array_merge($r->toArray(), [
            'deleted_at' => $r->deleted_at?->toIso8601String(),
            'deleted_by' => $r->deleted_by,
            'delete_reason' => $r->delete_reason,
            'deleted_by_name' => $names[$r->deleted_by] ?? null,
        ]))->values();
    }

    // Dec 2026 plan step 2 — read-only list of old data problems (Administration
    // > Data Check). Needs that page's View permission.
    public function dataCheck(Request $request)
    {
        $permissions = $request->user()->loadMissing('role')->role?->permissions;
        $allowed = ! $permissions || ! empty($permissions['fullAccess'])
            || ! empty($permissions['modules']['administration']['data-check']['view']);
        abort_unless($allowed, 403, 'You do not have permission to open Data Check.');

        return response()->json(CarcassDataCheck::run());
    }

    // Brings a deleted animal back, unless the same animal (Slaughter ID +
    // serial) has been weighed again meanwhile — that would make it double.
    public function restore(Request $request, int $id)
    {
        $authorizer = $this->authorizeWithCredentials($request, 'carcass-weight', 'carcass-weight', self::RESTORE_PERMISSION);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        return DB::transaction(function () use ($id, $authorizer, $reason) {
            $record = CarcassWeightRecord::withoutGlobalScope(CarcassWeightRecord::NOT_DELETED)
                ->whereKey($id)->lockForUpdate()->firstOrFail();
            if (! $record->deleted_at) {
                throw ValidationException::withMessages(['id' => ['This animal is not deleted.']]);
            }
            // Allowed on an ended slaughter too: it brings back the record
            // exactly as it was (e.g. a Data Check cleanup done by mistake).
            SlaughterRecord::whereKey($record->slaughter_record_id)->lockForUpdate()->first();
            $serial = CarcassWeightRecord::serialOf($record->carcass_animal_id);
            if ($serial !== '') {
                $active = CarcassWeightRecord::where('slaughter_record_id', $record->slaughter_record_id)
                    ->where(fn ($q) => $q->where('carcass_animal_id', $serial)->orWhere('carcass_animal_id', 'like', $serial.'/%'))
                    ->exists();
                if ($active) {
                    abort(409, "Animal {$serial} has been weighed again on this Slaughter ID — restoring the deleted one would make it double. Delete the new one first if the old one is right.");
                }
            }

            $was = ['deleted_at' => $record->deleted_at->toDateTimeString(), 'delete_reason' => $record->delete_reason];
            $record->forceFill(['deleted_at' => null, 'deleted_by' => null, 'delete_reason' => null])->save();
            $this->logEvent('Carcass Weight', 'Carcass Weight', $record->id, 'Update', $this->json([
                'animal' => $record->carcass_animal_id,
                'event' => 'Restored',
                'reason' => $reason,
                'restored_by' => $authorizer->name.' ('.$authorizer->email.')',
                'was_deleted_at' => $was['deleted_at'],
                'was_delete_reason' => $was['delete_reason'],
            ]), $authorizer);

            return $record->fresh();
        });
    }

    /** @return array{0: User, 1: string} */
    private function authorizeDelete(Request $request): array
    {
        $authorizer = $this->authorizeWithCredentials($request, 'carcass-weight', 'carcass-weight', 'delete', true);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        return [$authorizer, trim($reason)];
    }

    private function softDelete(CarcassWeightRecord $record, User $authorizer, string $reason, bool $dataCheckCleanup = false): void
    {
        if (! $dataCheckCleanup) {
            $this->refuseIfClosed((int) $record->slaughter_record_id, 'its animals cannot be deleted');
        }
        $snapshot = $record->toArray();
        $record->forceFill([
            'deleted_at' => now(),
            'deleted_by' => $authorizer->id,
            'delete_reason' => mb_substr($reason, 0, 500),
        ])->save();
        $this->logEvent('Carcass Weight', 'Carcass Weight', $record->id, 'Delete', $this->json([
            'reason' => $reason,
            'deleted_by' => $authorizer->name.' ('.$authorizer->email.')',
            'requested_by' => auth()->user()?->name,
        ] + ($dataCheckCleanup ? ['note' => 'old-data cleanup from Data Check'] : []) + $snapshot), $authorizer);
    }

    // Dec 2026 — open one locked piece again so it can be weighed again. The
    // person types their own email + password on the spot and a reason; their
    // role must have "Unlock Locked Weight" (given by an administrator).
    public function unlockPiece(Request $request, CarcassWeightRecord $carcassWeightRecord)
    {
        $authorizer = $this->authorizeWithCredentials($request, 'carcass-weight', 'carcass-weight', self::UNLOCK_PERMISSION);
        $data = $request->validate([
            'piece' => ['required', Rule::in(array_keys(CarcassWeightRecord::PIECE_COLUMNS))],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $code = $data['piece'];

        return DB::transaction(function () use ($carcassWeightRecord, $code, $data, $authorizer) {
            $record = CarcassWeightRecord::whereKey($carcassWeightRecord->id)->lockForUpdate()->firstOrFail();
            $this->refuseIfClosed((int) $record->slaughter_record_id, 'its pieces cannot be unlocked');
            if (! in_array($code, $record->lockedPieceCodes(), true)) {
                throw ValidationException::withMessages(['piece' => ["Piece {$code} is not locked."]]);
            }
            $column = CarcassWeightRecord::PIECE_COLUMNS[$code];
            $weight = (float) $record->{$column};
            $hooks = (array) ($record->piece_hook_weights ?? []);
            $hook = $hooks[$code] ?? $record->hook_weight;

            $locks = (array) $record->piece_weight_locks;
            unset($locks[$code]);
            unset($hooks[$code]);
            // Point 8 — weighed again from scratch: an old rejection/Minus no longer applies.
            $rejections = (array) ($record->piece_rejections ?? []);
            unset($rejections[$code]);
            $record->forceFill(['piece_rejections' => $rejections ?: null]);
            $record->update([
                'piece_weight_locks' => $locks ?: null,
                'piece_hook_weights' => $hooks ?: null,
                'locked' => false,
            ]);

            $this->logEvent('Carcass Weight', 'Carcass Piece', $record->id, 'Update', $this->json([
                'animal' => $record->carcass_animal_id,
                'piece' => $code,
                'event' => 'Unlocked',
                'weight_kg' => $weight,
                'hook_kg' => $hook !== null ? (float) $hook : null,
                'reason' => $data['reason'],
                'unlocked_by' => $authorizer->name.' ('.$authorizer->email.')',
            ]), $authorizer);

            return $record->fresh();
        });
    }

    // Dec 2026 (client list 8-12-2026, point 2) — correct a locked piece's
    // weight in one step, without unlocking it. The person types their own
    // email + password and a reason; their role must have "Edit Locked
    // Weight". The piece stays locked with the hook it was weighed with; the
    // animal's totals move by the same difference. Old + new go to the log.
    // 14 Dec 2026 — the same Edit also writes an old piece that was never
    // weighed (not locked yet): the typed net weight is saved and the piece
    // is locked at once. Any weight from 0 kg is taken here — it is typed by
    // hand on purpose; the 2 kg minimum stays for Scale -> Lock only.
    public function editPiece(Request $request, CarcassWeightRecord $carcassWeightRecord)
    {
        $authorizer = $this->authorizeWithCredentials($request, 'carcass-weight', 'carcass-weight', self::EDIT_LOCKED_PERMISSION);
        $data = $request->validate([
            'piece' => ['required', Rule::in(array_keys(CarcassWeightRecord::PIECE_COLUMNS))],
            'weight' => ['required', 'numeric', 'min:0', 'max:9999'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $code = $data['piece'];
        $new = round((float) $data['weight'], 2);

        return HubGuard::allowCorrection(fn () => DB::transaction(function () use ($carcassWeightRecord, $code, $new, $data, $authorizer) {
            $record = CarcassWeightRecord::whereKey($carcassWeightRecord->id)->lockForUpdate()->firstOrFail();
            $this->refuseIfClosed((int) $record->slaughter_record_id, 'its weights cannot be edited');
            $wasLocked = in_array($code, $record->lockedPieceCodes(), true);
            $column = CarcassWeightRecord::PIECE_COLUMNS[$code];
            $old = round((float) $record->{$column}, 2);
            if ($wasLocked && abs($new - $old) <= self::SAME_WEIGHT) {
                throw ValidationException::withMessages(['weight' => [sprintf('Piece %s is already %.2f kg.', $code, $old)]]);
            }
            $diff = $new - $old;
            $hooks = (array) ($record->piece_hook_weights ?? []);
            $hook = $hooks[$code] ?? $record->hook_weight;
            $changes = [
                $column => $new,
                'hanging_weight' => round(max(0, (float) $record->hanging_weight + $diff), 2),
                'final_carcass_weight' => round(max(0, (float) $record->final_carcass_weight + $diff), 2),
            ];
            if (! $wasLocked) {
                // Locked now, with the animal's hook (the weight typed is already without it).
                $changes['piece_weight_locks'] = [$code => true] + (array) ($record->piece_weight_locks ?? []);
                $hooks[$code] = $hook !== null ? (float) $hook : 0.0;
                $changes['piece_hook_weights'] = $hooks;
            }

            $record->update($changes);

            $this->logEvent('Carcass Weight', 'Carcass Piece', $record->id, 'Update', $this->json([
                'animal' => $record->carcass_animal_id,
                'piece' => $code,
                'event' => $wasLocked ? 'Weight edited' : 'Weight entered by hand and locked',
                'typed_by_hand' => true,
                'old_weight_kg' => $old,
                'new_weight_kg' => $new,
                'hook_kg' => $hook !== null ? (float) $hook : null,
                'reason' => trim($data['reason']),
                'edited_by' => $authorizer->name.' ('.$authorizer->email.')',
            ]), $authorizer);
            Notify::handEdited($record, $code, $old, $new, $wasLocked, $data['reason'] ?? null, $authorizer);

            return $record->fresh();
        }));
    }

    // Client list 8-12-2026 point 8 — REJECTED: a locked piece found bad
    // later is rejected as a whole. Its full net weight (without hook) counts
    // as rejection weight until it is trimmed with Minus. Saved at once.
    public function rejectPiece(Request $request, CarcassWeightRecord $carcassWeightRecord)
    {
        $this->requireRejectPermission($request);
        $code = $request->validate(['piece' => ['required', Rule::in(array_keys(CarcassWeightRecord::PIECE_COLUMNS))]])['piece'];

        return $this->changeRejection($carcassWeightRecord, $code, 'its pieces cannot be rejected', function (CarcassWeightRecord $record, array $entry, float $weight) use ($code) {
            if (($entry['status'] ?? null) === 'rejected') {
                throw ValidationException::withMessages(['piece' => ["Piece {$code} is already rejected."]]);
            }
            // Point 9 — never rejected twice: a piece already rejected on the
            // End Slaughter screen (Tag IDs) cannot be rejected here as well.
            $serial = explode('/', (string) $record->carcass_animal_id)[0];
            $endIds = (array) (SlaughterRecord::whereKey($record->slaughter_record_id)
                ->first(['id', 'rejected_piece_ids'])?->rejected_piece_ids ?? []);
            foreach ($endIds as $tagId) {
                $parts = explode('/', (string) $tagId);
                if (($parts[0] ?? '') === $serial && ($parts[1] ?? '') === $code) {
                    throw ValidationException::withMessages(['piece' => [
                        "Piece {$serial}/{$code} is already rejected on the End Slaughter screen — it cannot be rejected twice.",
                    ]]);
                }
            }

            return [
                ['status' => 'rejected', 'at' => now()->toIso8601String(), 'by' => auth()->user()?->name] + array_intersect_key($entry, ['original_kg' => 1, 'minus_kg' => 1]),
                ['event' => 'Rejected', 'weight_kg' => $weight],
            ];
        });
    }

    // MINUS: a rejected piece is cleaned, weighed again and accepted. Only a
    // smaller weight is possible (never more than it was). The cut-off part
    // is NOT rejection weight; the piece is accepted with the new weight and
    // the animal's totals go down by the cut-off part.
    public function minusPiece(Request $request, CarcassWeightRecord $carcassWeightRecord)
    {
        $this->requireRejectPermission($request);
        $data = $request->validate([
            'piece' => ['required', Rule::in(array_keys(CarcassWeightRecord::PIECE_COLUMNS))],
            'minus' => ['required', 'numeric', 'gt:0', 'max:9999'],
        ]);
        $code = $data['piece'];
        $minus = round((float) $data['minus'], 2);

        return $this->changeRejection($carcassWeightRecord, $code, 'its pieces cannot be changed', function (CarcassWeightRecord $record, array $entry, float $weight) use ($code, $minus) {
            if (($entry['status'] ?? null) !== 'rejected') {
                throw ValidationException::withMessages(['piece' => ["Piece {$code} is not rejected — Minus is only for a rejected piece."]]);
            }
            $new = round($weight - $minus, 2);
            if ($new < self::MIN_LOCKED_PIECE_KG) {
                throw ValidationException::withMessages(['minus' => [sprintf(
                    'Piece %s is %.2f kg — taking off %.2f kg leaves %.2f kg (under %s kg). Use a smaller number, or leave it rejected.',
                    $code, $weight, $minus, $new, rtrim(rtrim(number_format(self::MIN_LOCKED_PIECE_KG, 2), '0'), '.'),
                )]]);
            }
            $column = CarcassWeightRecord::PIECE_COLUMNS[$code];
            $record->forceFill([
                $column => $new,
                'hanging_weight' => round(max(0, (float) $record->hanging_weight - $minus), 2),
                'final_carcass_weight' => round(max(0, (float) $record->final_carcass_weight - $minus), 2),
            ]);

            return [
                ['status' => 'reweighed', 'original_kg' => $weight, 'minus_kg' => $minus, 'at' => now()->toIso8601String(), 'by' => auth()->user()?->name],
                ['event' => 'Reweighed (Minus)', 'old_weight_kg' => $weight, 'minus_kg' => $minus, 'new_weight_kg' => $new],
            ];
        });
    }

    // A piece rejected by mistake: the person types their own email +
    // password and a reason; their role must have "Reject Piece".
    public function undoReject(Request $request, CarcassWeightRecord $carcassWeightRecord)
    {
        $authorizer = $this->authorizeWithCredentials($request, 'carcass-weight', 'carcass-weight', self::REJECT_PERMISSION);
        $data = $request->validate([
            'piece' => ['required', Rule::in(array_keys(CarcassWeightRecord::PIECE_COLUMNS))],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $code = $data['piece'];

        return $this->changeRejection($carcassWeightRecord, $code, 'its pieces cannot be changed', function (CarcassWeightRecord $record, array $entry, float $weight) use ($code, $data, $authorizer) {
            if (($entry['status'] ?? null) !== 'rejected') {
                throw ValidationException::withMessages(['piece' => ["Piece {$code} is not rejected."]]);
            }

            return [
                null,
                ['event' => 'Rejection undone', 'weight_kg' => $weight, 'reason' => trim($data['reason']),
                    'undone_by' => $authorizer->name.' ('.$authorizer->email.')'],
            ];
        }, $authorizer);
    }

    private function requireRejectPermission(Request $request): void
    {
        $permissions = $request->user()->loadMissing('role')->role?->permissions;
        $allowed = ! $permissions || ! empty($permissions['fullAccess'])
            || ! empty($permissions['modules']['carcass-weight']['carcass-weight']['custom'][self::REJECT_PERMISSION]);
        abort_unless($allowed, 403, 'You do not have permission to reject pieces.');
    }

    /**
     * Shared by reject / minus / undo: the piece must be locked and its
     * Slaughter ID not ended. $change gets the record, the piece's current
     * rejection entry and its net weight, and returns [new entry or null,
     * log details]. Saved and logged at once (Event Log, "Carcass Piece").
     */
    private function changeRejection(CarcassWeightRecord $carcassWeightRecord, string $code, string $closedText, callable $change, ?User $authorizer = null)
    {
        return DB::transaction(function () use ($carcassWeightRecord, $code, $closedText, $change, $authorizer) {
            $record = CarcassWeightRecord::whereKey($carcassWeightRecord->id)->lockForUpdate()->firstOrFail();
            $this->refuseIfClosed((int) $record->slaughter_record_id, $closedText);
            if (! in_array($code, $record->lockedPieceCodes(), true)) {
                throw ValidationException::withMessages(['piece' => ["Piece {$code} is not locked yet — weigh and lock it first."]]);
            }
            $column = CarcassWeightRecord::PIECE_COLUMNS[$code];
            $weight = round((float) $record->{$column}, 2);
            $all = (array) ($record->piece_rejections ?? []);
            [$entry, $log] = $change($record, (array) ($all[$code] ?? []), $weight);
            if ($entry === null) {
                unset($all[$code]);
            } else {
                $all[$code] = $entry;
            }
            $record->forceFill(['piece_rejections' => $all ?: null])->save();

            $this->logEvent('Carcass Weight', 'Carcass Piece', $record->id, 'Update', $this->json(
                ['animal' => $record->carcass_animal_id, 'piece' => $code] + $log,
            ), $authorizer);

            return $record->fresh();
        });
    }

    /**
     * Client list 8-12-2026 points 17/21 — Data Check > "Hook weight not taken
     * off": takes the hook (e.g. 2.3 kg, typed by the admin) off every weighed
     * piece of the ticked animals, once. Hanging weight (the scale readings)
     * stays; pieces, total and Hook Weight are corrected. Also on ended
     * slaughters (an old-data correction), with the person's own password, the
     * "Edit Locked Weight" permission and a reason; each animal logged.
     */
    public function hookFix(Request $request)
    {
        $authorizer = $this->authorizeWithCredentials($request, 'carcass-weight', 'carcass-weight', self::EDIT_LOCKED_PERMISSION);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
            'ids.*' => ['integer'],
            'hook' => ['required', 'numeric', 'gt:0', 'max:20'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $hook = round((float) $data['hook'], 2);
        $reason = trim($data['reason']);

        return response()->json(HubGuard::allowCorrection(fn () => DB::transaction(function () use ($data, $hook, $reason, $authorizer) {
            $fixed = [];
            $skipped = [];
            foreach (CarcassWeightRecord::whereIn('id', $data['ids'])->lockForUpdate()->orderBy('id')->get() as $record) {
                $serial = CarcassWeightRecord::serialOf($record->carcass_animal_id);
                if (! CarcassDataCheck::hookNotTakenOff($record)) {
                    $skipped[] = ['id' => $record->id, 'animal' => $serial, 'reason' => 'hook already taken off'];

                    continue;
                }
                $codes = CarcassDataCheck::weighedPieces($record);
                $before = [];
                $after = [];
                foreach ($codes as $code) {
                    $column = CarcassWeightRecord::PIECE_COLUMNS[$code];
                    $before[$code] = round((float) $record->{$column}, 2);
                    $after[$code] = round($before[$code] - $hook, 2);
                }
                $light = array_filter($after, fn (float $w) => $w < self::MIN_LOCKED_PIECE_KG);
                if ($light) {
                    $skipped[] = ['id' => $record->id, 'animal' => $serial,
                        'reason' => 'taking off the hook leaves '.implode(', ', array_keys($light)).' under '.self::MIN_LOCKED_PIECE_KG.' kg'];

                    continue;
                }

                $change = [
                    'hook_weight' => $hook,
                    'final_carcass_weight' => round((float) $record->final_carcass_weight - $hook * count($codes), 2),
                    'piece_hook_weights' => array_merge((array) ($record->piece_hook_weights ?? []), array_fill_keys($codes, $hook)),
                ];
                foreach ($after as $code => $weight) {
                    $change[CarcassWeightRecord::PIECE_COLUMNS[$code]] = $weight;
                }
                // A piece trimmed with Minus keeps its "before" weight without the hook too.
                $rejections = (array) ($record->piece_rejections ?? []);
                foreach ($rejections as $code => $entry) {
                    if (isset($entry['original_kg'], $after[$code])) {
                        $rejections[$code]['original_kg'] = round((float) $entry['original_kg'] - $hook, 2);
                    }
                }
                if ($rejections) {
                    $change['piece_rejections'] = $rejections;
                }
                $oldHook = (float) $record->hook_weight;
                $oldTotal = (float) $record->final_carcass_weight;
                $record->forceFill($change)->save();

                $this->logEvent('Carcass Weight', 'Carcass Weight', $record->id, 'Update', $this->json([
                    'event' => 'Hook taken off (Data Check)',
                    'animal' => $record->carcass_animal_id,
                    'hook_kg' => $hook,
                    'old_hook_kg' => $oldHook,
                    'before' => $before,
                    'after' => $after,
                    'old_total_kg' => $oldTotal,
                    'new_total_kg' => (float) $record->final_carcass_weight,
                    'reason' => $reason,
                    'done_by' => $authorizer->name.' ('.$authorizer->email.')',
                ]), $authorizer);
                $fixed[] = $record->id;
            }

            return ['fixed' => $fixed, 'skipped' => $skipped];
        })));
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
    public function approve(Request $request, CarcassWeightRecord $carcassWeightRecord)
    {
        $this->refuseWithoutApprove($request);
        if ($carcassWeightRecord->in_progress) {
            return response()->json(['message' => 'This animal is still being weighed. Finish the weighing session (Save) first.'], 422);
        }
        $carcassWeightRecord->update(['supervisor_approval' => 'Approved']);
        $this->logEvent('Carcass Weight', 'Carcass Weight', $carcassWeightRecord->id, 'Approve', 'Approved');

        return $carcassWeightRecord;
    }

    /**
     * Client list 8-12-2026 point 29 — "Approve all" of a Slaughter ID in ONE
     * request (it sent one request per animal, one after another: 239 animals
     * took minutes). Animals still being weighed or already approved are
     * skipped; each approved animal is logged as before. Answers only id +
     * version per animal, so the screen updates without reloading the list.
     */
    public function approveMany(Request $request)
    {
        $this->refuseWithoutApprove($request);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
            'ids.*' => ['integer'],
        ]);

        return response()->json(DB::transaction(function () use ($data) {
            $approved = [];
            $skipped = [];
            foreach (CarcassWeightRecord::whereIn('id', $data['ids'])->lockForUpdate()->orderBy('id')->get() as $record) {
                if ($record->in_progress) {
                    $skipped[] = ['id' => $record->id, 'reason' => 'still being weighed'];

                    continue;
                }
                if ($record->supervisor_approval === 'Approved') {
                    $skipped[] = ['id' => $record->id, 'reason' => 'already approved'];

                    continue;
                }
                $record->update(['supervisor_approval' => 'Approved']);
                $this->logEvent('Carcass Weight', 'Carcass Weight', $record->id, 'Approve', 'Approved');
                $approved[] = ['id' => $record->id, 'version' => (int) $record->version];
            }

            return ['approved' => $approved, 'skipped' => $skipped];
        }));
    }

    /** The signed-in user's role must have Carcass Weight > Approve (as the screen asks). */
    private function refuseWithoutApprove(Request $request): void
    {
        $permissions = $request->user()?->role?->permissions;
        if (is_array($permissions) && empty($permissions['fullAccess'])
            && empty($permissions['modules']['carcass-weight']['carcass-weight']['custom']['approve'])) {
            abort(403, 'Your role does not have permission to approve carcass weight records. Ask an administrator.');
        }
    }

    /** Checks the piece rules, keeps locked pieces' hooks, saves, and logs before/after. */
    private function applyUpdate(CarcassWeightRecord $record, array $data, ?string $note = null, ?int $expectedVersion = null): CarcassWeightRecord
    {
        unset($data['client_uuid'], $data['version']); // fixed once the record exists / kept by the server

        // A locked piece keeps the hook it was weighed with.
        $oldHooks = (array) ($record->piece_hook_weights ?? []);
        if (array_key_exists('piece_hook_weights', $data) || $oldHooks) {
            $hooks = array_key_exists('piece_hook_weights', $data) ? (array) ($data['piece_hook_weights'] ?? []) : $oldHooks;
            foreach ($record->lockedPieceCodes() as $code) {
                if (array_key_exists($code, $oldHooks)) {
                    $hooks[$code] = $oldHooks[$code];
                }
            }
            $data['piece_hook_weights'] = $hooks ?: null;
        }

        // Client list 8-12-2026 points 12-13 — a re-weighed piece given to a
        // customer at End Slaughter keeps that customer; an ordinary save
        // (an older copy, a Slaughter edit) cannot take it back.
        $sales = (array) ($record->piece_sales ?? []);
        if ($sales && array_key_exists('piece_customers', $data)) {
            $customers = (array) ($data['piece_customers'] ?? []);
            foreach ($sales as $code => $sale) {
                if (! empty($sale['customer_id'])) {
                    $customers[$code] = (int) $sale['customer_id'];
                }
            }
            $data['piece_customers'] = $customers ?: null;
        }

        // Dec 2026 step 7 — made on an older copy: refused, unless it changes
        // nothing (the same save sent again after its answer was lost).
        if ($expectedVersion !== null && $expectedVersion !== (int) $record->version) {
            if ($this->changesNothing($record, $data)) {
                return $record->fresh();
            }
            $this->refuseStaleCopy($record);
        }

        $weighing = array_intersect_key($data, array_flip(self::WEIGHING_FIELDS));
        if (! $this->changesNothing($record, $weighing)) {
            $this->refuseIfClosed((int) $record->slaughter_record_id, 'the weights of its animals cannot change');
            if (isset($data['slaughter_record_id']) && (int) $data['slaughter_record_id'] !== (int) $record->slaughter_record_id) {
                $this->refuseIfClosed((int) $data['slaughter_record_id'], 'no animal can be moved into it');
            }
        }

        if ($errors = $this->pieceRuleErrors($record, $data)) {
            throw ValidationException::withMessages(['piece_weight_locks' => $errors]);
        }

        $oldLocks = $record->lockedPieceCodes();
        $record->fill($data);
        $before = array_intersect_key($record->getOriginal(), array_diff_key($record->getDirty(), ['updated_at' => 1]));
        $record->save();
        CaptureEvidence::linkToRecord($record);

        $logged = $data;
        if ($before) {
            $logged['before'] = $before;
        }
        if ($note) {
            $logged['note'] = $note;
        }
        $this->logEvent('Carcass Weight', 'Carcass Weight', $record->id, 'Update', $this->json($logged));
        $this->logPieceLocks($record, $oldLocks, $record->lockedPieceCodes());

        return $record->fresh();
    }

    // Dec 2026 step 6 — 409 when the Slaughter ID has been ended. Read with a
    // shared lock so End Slaughter (which locks the row) waits for this save.
    private function refuseIfClosed(int $slaughterId, string $what): void
    {
        $slaughter = SlaughterRecord::whereKey($slaughterId)->sharedLock()->first(['id', 'animal_code', 'processing_status']);
        if ($slaughter && $slaughter->processing_status === 'Completed') {
            throw new HttpResponseException(response()->json([
                'message' => "Slaughter {$slaughter->animal_code} is ended (End Slaughter done) — {$what}. Reopen it first if a change is really needed.",
                'slaughter_closed' => true,
            ], 409));
        }
    }

    // True when saving $data would leave the record as it is. Compared by
    // value (30 = "30.00", same date, same list), not as Laravel's dirty check.
    private function changesNothing(CarcassWeightRecord $record, array $data): bool
    {
        foreach ($data as $key => $value) {
            if (! in_array($key, $record->getFillable(), true)) {
                continue;
            }
            $current = $record->getAttribute($key);
            $same = match (true) {
                $current instanceof \DateTimeInterface => $value !== null && $value !== ''
                    && Carbon::parse($value)->equalTo($current),
                is_array($current) || is_array($value) => (array) ($current ?? []) == (array) ($value ?? []),
                is_bool($current) => $current === (bool) $value,
                is_numeric($current) && is_numeric($value) => abs((float) $current - (float) $value) < 0.0001,
                default => (string) ($current ?? '') === (string) ($value ?? ''),
            };
            if (! $same) {
                return false;
            }
        }

        return true;
    }

    // 409 with who changed it last and when (the app shows the time in the
    // PC's own clock) and the server's copy, so the app can show it at once.
    private function refuseStaleCopy(CarcassWeightRecord $record): never
    {
        $last = EventLog::where('module', 'Carcass Weight')
            ->where('record_id', (string) $record->id)
            ->latest('id')
            ->first();
        $who = $last?->user_id ? User::whereKey($last->user_id)->value('name') : null;
        $serial = CarcassWeightRecord::serialOf($record->carcass_animal_id);

        throw new HttpResponseException(response()->json([
            'message' => "Animal {$serial} was changed on another PC".($who ? " by {$who}" : '')
                .' after this screen loaded it — your change was not saved. It now shows the latest copy; make your change again if it is still needed.',
            'conflict' => true,
            'changed_by' => $who,
            'changed_at' => $last?->logged_at ? Carbon::parse($last->logged_at)->toIso8601String() : null,
            'record' => $record->fresh(),
        ], 409));
    }

    /**
     * The weighing rules every save must keep, whatever app or version sent it:
     * - a locked piece stays locked and keeps its weight;
     * - the cut type cannot change once a piece is locked;
     * - a piece is locked only with at least MIN_LOCKED_PIECE_KG (not an empty hook).
     *
     * @return string[] one message per broken rule
     */
    private function pieceRuleErrors(?CarcassWeightRecord $existing, array $data): array
    {
        $serial = CarcassWeightRecord::serialOf($data['carcass_animal_id'] ?? $existing?->carcass_animal_id);
        $animal = $serial !== '' ? "animal {$serial}" : 'this animal';
        $oldLocks = $existing ? $existing->lockedPieceCodes() : [];
        $newLocks = array_key_exists('piece_weight_locks', $data)
            ? array_keys(array_filter((array) ($data['piece_weight_locks'] ?? [])))
            : $oldLocks;
        $errors = [];

        if ($oldLocks && array_key_exists('cut_type', $data)
            && ($data['cut_type'] ?: 'Quarter') !== ($existing->cut_type ?: 'Quarter')) {
            $errors[] = "The cut type of {$animal} cannot change: some of its pieces are already locked.";
        }

        foreach ($oldLocks as $code) {
            if (! in_array($code, $newLocks, true)) {
                $errors[] = "Piece {$code} of {$animal} is locked. Only a user allowed to unlock locked weights can open it again.";

                continue;
            }
            $column = CarcassWeightRecord::PIECE_COLUMNS[$code] ?? null;
            if ($column && array_key_exists($column, $data)) {
                $old = (float) $existing->{$column};
                $new = (float) $data[$column];
                if (abs($new - $old) > self::SAME_WEIGHT) {
                    $errors[] = sprintf('Piece %s of %s is locked at %.2f kg — it cannot be changed to %.2f kg.', $code, $animal, $old, $new);
                }
            }
        }

        foreach (array_diff($newLocks, $oldLocks) as $code) {
            $column = CarcassWeightRecord::PIECE_COLUMNS[$code] ?? null;
            if (! $column) {
                continue;
            }
            $net = (float) ($data[$column] ?? $existing?->{$column} ?? 0);
            if ($net < self::MIN_LOCKED_PIECE_KG) {
                $errors[] = sprintf('Piece %s of %s cannot be locked at %.2f kg: under %s kg means there was no piece on the scale (only the hook).',
                    $code, $animal, $net, rtrim(rtrim(number_format(self::MIN_LOCKED_PIECE_KG, 2), '0'), '.'));
            }
            // Client list 8-12-2026 points 17/21 — every piece hangs on a hook:
            // never locked with hook 0 (the hook would stay in the weight).
            $hooks = array_key_exists('piece_hook_weights', $data)
                ? (array) ($data['piece_hook_weights'] ?? [])
                : (array) ($existing?->piece_hook_weights ?? []);
            $hook = (float) ($hooks[$code] ?? $data['hook_weight'] ?? $existing?->hook_weight ?? 0);
            if ($hook <= 0) {
                $errors[] = "Piece {$code} of {$animal} cannot be locked with Hook Weight 0 kg — set the batch's Hook Weight (e.g. 2.3 kg) first.";
            }
        }

        return $errors;
    }

    /** One Event Log line per newly locked piece (Event Logs > screen "Carcass Piece"). */
    private function logPieceLocks(CarcassWeightRecord $record, array $before, array $after): void
    {
        $hooks = (array) ($record->piece_hook_weights ?? []);
        foreach (array_diff($after, $before) as $code) {
            $column = CarcassWeightRecord::PIECE_COLUMNS[$code] ?? null;
            if (! $column) {
                continue;
            }
            $weight = (float) $record->{$column};
            $hook = $hooks[$code] ?? $record->hook_weight;
            $this->logEvent('Carcass Weight', 'Carcass Piece', $record->id, 'Update', $this->json([
                'animal' => $record->carcass_animal_id,
                'piece' => $code,
                'event' => 'Locked',
                'weight_kg' => $weight,
                'hook_kg' => $hook !== null ? (float) $hook : null,
                'scale_reading_kg' => $hook !== null ? round($weight + (float) $hook, 2) : null,
            ]));
        }
    }

    private function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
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
            // Dec 2026 step 7 — the version the app's copy had (see applyUpdate).
            'version' => ['nullable', 'integer', 'min:1'],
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
            'reference_no' => ['nullable', 'string', 'max:100'],
            'comments' => ['nullable', 'string', 'max:1000'],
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
            'piece_hook_weights' => ['nullable', 'array'],
            'piece_hook_weights.*' => ['nullable', 'numeric', 'min:0'],
            'in_progress' => ['sometimes', 'boolean'],
        ];
    }
}
