<?php

namespace App\Http\Controllers;

use App\Models\SyncOutboxLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/** What desktop Server Settings shows about Local → online sync. */
class SyncStatusController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $firstUnsent = SyncOutboxLine::whereNull('sent_at')->orderBy('id')->first();
        $lastSuccess = SyncOutboxLine::max('sent_at');
        $lastError = $firstUnsent?->last_error
            ?? SyncOutboxLine::whereNotNull('last_error')
                ->where(fn ($q) => $q->where('sent_at', '>=', now()->subDay())->orWhereNull('sent_at'))
                ->orderByDesc('id')->value('last_error');

        return response()->json([
            'role' => (string) config('sync.role'),
            'pending' => SyncOutboxLine::whereNull('sent_at')->count(),
            'last_success_at' => $lastSuccess ? Carbon::parse($lastSuccess)->toIso8601String() : null,
            'last_error' => $lastError,
            'oldest_pending_at' => $firstUnsent?->created_at?->toIso8601String(),
        ]);
    }
}
