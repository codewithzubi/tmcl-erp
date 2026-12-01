<?php

namespace App\Http\Controllers;

use App\Support\Numbering;
use App\Support\NumberSeries;
use App\Support\Sync\SyncRole;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Two-way sync, online hub: hands number packets to the factory Local
 * Server (POST /api/sync/blocks, X-Sync-Key). One call can ask for several
 * series; each answer is a range the hub itself will never use.
 */
class SyncBlocksController extends Controller
{
    public function __invoke(Request $request)
    {
        if (! SyncRole::isHub()) {
            abort(404);
        }

        $key = (string) config('sync.key');
        if ($key === '' || ! hash_equals($key, (string) $request->header('X-Sync-Key'))) {
            return response()->json(['message' => 'Invalid sync key.'], 401);
        }

        $data = $request->validate([
            'requests' => ['required', 'array', 'min:1', 'max:100'],
            'requests.*.series' => ['required', 'string', Rule::in(NumberSeries::keys())],
            'requests.*.size' => ['required', 'integer', 'min:1', 'max:5000'],
        ]);

        $blocks = [];
        foreach ($data['requests'] as $ask) {
            $blocks[] = ['series' => $ask['series']] + Numbering::grant($ask['series'], (int) $ask['size'], 'factory');
        }

        return response()->json(['blocks' => $blocks]);
    }
}
