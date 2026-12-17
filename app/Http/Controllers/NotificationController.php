<?php

namespace App\Http\Controllers;

use App\Support\Sync\SyncOutbox;
use App\Models\AppNotification;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class NotificationController extends Controller
{
    // A notification is visible to a user if it's addressed to them
    // specifically, or has no user_id at all (a broadcast to everyone).
    private function visibleToCurrentUser($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('user_id')->orWhere('user_id', auth()->id());
        });
    }

    public function index(Request $request)
    {
        return $this->visibleToCurrentUser(AppNotification::query())
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->category))
            ->when($request->boolean('unread_only'), fn ($q) => $q->where('read', false))
            ->latest()
            ->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'user_id' => ['nullable', 'exists:users,id'],
            'category' => ['nullable', Rule::in(['Event', 'Alert'])],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);

        return AppNotification::create($data);
    }

    public function markRead(AppNotification $notification)
    {
        // 15 Dec 2026 — only your own (or an everyone) notification.
        abort_if($notification->user_id !== null && (int) $notification->user_id !== (int) auth()->id(), 404);
        $notification->update(['read' => true]);

        return $notification;
    }

    public function markAllRead(Request $request)
    {
        $ids = $this->visibleToCurrentUser(AppNotification::query())->where('read', false)->pluck('id')->all();
        AppNotification::whereIn('id', $ids)->update(['read' => true]); // sync: recorded
        SyncOutbox::recordRows('app_notifications', $ids, ['read']);

        return response()->noContent();
    }

    public function destroy(AppNotification $notification)
    {
        abort_if($notification->user_id !== null && (int) $notification->user_id !== (int) auth()->id(), 404);
        $notification->delete();

        return response()->noContent();
    }
}
