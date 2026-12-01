<?php

namespace App\Http\Controllers;

use App\Support\Sync\SchemaVersion;
use App\Support\Sync\SyncApplier;
use App\Support\Sync\SyncClock;
use App\Support\Sync\SyncRole;
use App\Support\Sync\SyncRowTimes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Online (mirror, or two-way hub): applies a batch of outbox lines from the
 * factory Local Server, in order, all or nothing. Same ids as the factory;
 * replaying a batch gives the same rows.
 */
class SyncReceiveController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! SyncRole::acceptsPush()) {
            abort(404);
        }

        $key = (string) config('sync.key');
        if ($key === '' || ! hash_equals($key, (string) $request->header('X-Sync-Key'))) {
            return response()->json(['message' => 'Invalid sync key.'], 401);
        }

        $data = $request->validate([
            'schema_version' => ['required', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.table_name' => ['required', 'string'],
            'lines.*.record_id' => ['required', 'integer'],
            'lines.*.operation' => ['required', 'in:upsert,delete,delta'],
            'lines.*.payload' => ['nullable', 'array'],
            'lines.*.changed_columns' => ['nullable', 'array'],
            'lines.*.changed_at' => ['nullable', 'string', 'max:32'],
            'lines.*.group_id' => ['nullable', 'string', 'max:36'],
            'lines.*.file' => ['nullable', 'array'],
        ]);

        if ($data['schema_version'] !== SchemaVersion::current()) {
            return response()->json(['message' => 'The online server is on a different version — update the online server first'], 409);
        }

        [$files, $bad] = SyncApplier::check($data['lines']);
        if ($bad !== null) {
            return $this->badLine(...$bad);
        }

        $parked = 0;
        try {
            DB::transaction(function () use ($data, $files, &$parked) {
                $ids = array_map('intval', array_column($data['lines'], 'id'));
                $done = DB::table('sync_applied_lines')->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
                // already applied by an earlier copy of this batch → skipped
                $todo = array_values(array_filter($data['lines'], fn ($l) => ! in_array((int) $l['id'], $done, true)));
                // A save the database refuses is parked as a conflict; the rest goes on.
                $parked = SyncApplier::applyBatch($todo, $files, 'factory');
                $new = array_values(array_diff($ids, $done));
                if ($new !== []) {
                    DB::table('sync_applied_lines')->insert(array_map(fn ($id) => ['id' => $id, 'applied_at' => now()], $new)); // sync: recorded (never synced)
                }
                DB::table('sync_applied_lines')->where('applied_at', '<', now()->subDays((int) config('sync.retention_days')))->delete(); // sync: recorded (never synced)
                SyncRowTimes::prune();
            });
        } catch (Throwable $e) {
            $message = SyncApplier::safeMessage($e);
            Log::warning('Sync receive failed: '.$message);

            return $this->badLine(end($data['lines']), $message);
        }

        return response()->json([
            'applied_through' => (int) max(array_column($data['lines'], 'id')),
            'parked' => $parked,
            'server_time' => SyncClock::now(),
        ]);
    }

    private function badLine(array $line, string $message): JsonResponse
    {
        return response()->json(['message' => mb_substr($message, 0, 500), 'line_id' => (int) $line['id']], 422);
    }
}
