<?php

namespace App\Http\Controllers;

use App\Models\SyncOutboxLine;
use App\Support\Numbering;
use App\Support\NumberSeries;
use App\Support\Sync\SyncClockCheck;
use App\Support\Sync\SyncRole;
use App\Support\Sync\SyncState;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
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

        $extra = [];
        if (SyncRole::isFactory()) {
            $pullError = SyncState::get('pull_last_error');
            // The desktop box shows one error line: push first, then pull.
            $lastError ??= $pullError ? 'From online: '.$pullError : null;
            $low = array_values(array_filter(
                NumberSeries::keys(),
                fn ($s) => Numbering::reserveLeft($s) < NumberSeries::packetSize($s),
            ));
            $lastError ??= $low !== [] ? 'Numbers running low (check internet): '.implode(', ', $low) : null;
            $lastError ??= SyncClockCheck::warning();
            $open = DB::table('sync_conflicts')->whereNull('resolved_at')->count();
            $lastError ??= $open > 0 ? "{$open} sync conflict(s) not applied — see Event Logs (module Sync)" : null;
            $extra = [
                'mode' => 'factory',
                'pull_last_ok_at' => SyncState::get('pull_last_ok_at'),
                'pull_last_error' => $pullError,
                'reserve_low' => $low,
            ];
        }

        return response()->json([
            // The desktop app shows its "Online sync" box for "source"; the
            // two-way factory sends too, so it answers the same.
            'role' => SyncRole::isFactory() ? 'source' : (string) config('sync.role'),
            'pending' => SyncOutboxLine::whereNull('sent_at')->count(),
            'last_success_at' => $lastSuccess ? Carbon::parse($lastSuccess)->toIso8601String() : null,
            'last_error' => $lastError,
            'oldest_pending_at' => $firstUnsent?->created_at?->toIso8601String(),
        ] + $extra);
    }
}
