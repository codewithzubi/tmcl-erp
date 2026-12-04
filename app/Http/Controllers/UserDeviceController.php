<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Http\Request;

/**
 * Administration > Users > Laptops: the laptops a user signed in to the
 * desktop app from, and which of them are approved (see App\Support\DeviceLock).
 */
class UserDeviceController extends Controller
{
    public function index(User $user)
    {
        return $user->devices()->with('approver:id,name')->orderByDesc('last_seen_at')->get();
    }

    public function approve(Request $request, User $user, UserDevice $device)
    {
        abort_unless($device->user_id === $user->id, 404);
        $device->update([
            'status' => 'Approved',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        return $device->load('approver:id,name');
    }

    // Removing a laptop is a change to the user, so it is POST (Users > Edit),
    // not DELETE (Users > Delete).
    public function remove(User $user, UserDevice $device)
    {
        abort_unless($device->user_id === $user->id, 404);
        $device->delete();

        return response()->noContent();
    }
}
