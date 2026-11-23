<?php

namespace App\Http\Controllers;

use App\Models\EventLog;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EventLogController extends Controller
{
    public function index(Request $request)
    {
        return EventLog::with('user')
            ->when($request->filled('module'), fn ($q) => $q->where('module', $request->module))
            ->when($request->filled('action'), fn ($q) => $q->where('action', $request->action))
            ->when($request->filled('record_id'), fn ($q) => $q->where('record_id', $request->record_id))
            ->latest('logged_at')
            ->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'user_id' => ['nullable', 'exists:users,id'],
            'role' => ['nullable', 'string'],
            'module' => ['nullable', 'string'],
            'screen' => ['nullable', 'string'],
            'record_id' => ['nullable', 'string'],
            'action' => ['nullable', Rule::in(['Create', 'Update', 'Delete', 'Approve', 'Reject', 'Login', 'Logout', 'View', 'Download'])],
            'new_value' => ['nullable', 'string'],
            'ip_address' => ['nullable', 'string'],
            'device_info' => ['nullable', 'string'],
        ]);

        // The table needs module / screen / action. The app's automatic audit
        // entries send no screen, so fill sensible values instead of failing.
        $data['module'] = filled($data['module'] ?? null) ? $data['module'] : 'General';
        $data['screen'] = filled($data['screen'] ?? null) ? $data['screen'] : $data['module'];
        $data['action'] ??= 'Update';
        $data['ip_address'] ??= $request->ip();
        $data['device_info'] ??= $request->userAgent();
        $data['logged_at'] = now();

        return EventLog::create($data);
    }

    public function show(EventLog $eventLog)
    {
        return $eventLog->load('user');
    }

    public function destroy(EventLog $eventLog)
    {
        $eventLog->delete();

        return response()->noContent();
    }
}
