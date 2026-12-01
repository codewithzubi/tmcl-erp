<?php

namespace App\Http\Controllers;

use App\Models\SyncOutboxLine;
use App\Support\Sync\SchemaVersion;
use App\Support\Sync\SyncBatch;
use App\Support\Sync\SyncClock;
use App\Support\Sync\SyncRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Online hub (two-way sync): the factory Local Server asks "what changed
 * on the web after line N?" (POST /api/sync/pull, X-Sync-Key). Asking
 * after N also says the factory has applied every line up to N, so those
 * are marked sent here.
 */
class SyncPullController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! SyncRole::isHub()) {
            abort(404);
        }

        $key = (string) config('sync.key');
        if ($key === '' || ! hash_equals($key, (string) $request->header('X-Sync-Key'))) {
            return response()->json(['message' => 'Invalid sync key.'], 401);
        }

        $data = $request->validate([
            'schema_version' => ['required', 'string'],
            'after' => ['required', 'integer', 'min:0'],
        ]);

        if ($data['schema_version'] !== SchemaVersion::current()) {
            return response()->json(['message' => 'The Local Server and the online server are on different versions — update both'], 409);
        }

        $after = (int) $data['after'];
        SyncOutboxLine::whereNull('sent_at')->where('id', '<=', $after)
            ->update(['sent_at' => now(), 'last_error' => null]); // sync: recorded (outbox bookkeeping, never synced)
        SyncOutboxLine::whereNotNull('sent_at')
            ->where('sent_at', '<', now()->subDays((int) config('sync.retention_days')))
            ->delete(); // sync: recorded (outbox bookkeeping, never synced)

        // Lines of one web save never split across two answers (see SyncBatch).
        $batch = SyncBatch::take(SyncOutboxLine::where('id', '>', $after));

        return response()->json(['lines' => $batch['lines'], 'more' => $batch['more'], 'server_time' => SyncClock::now()]);
    }
}
