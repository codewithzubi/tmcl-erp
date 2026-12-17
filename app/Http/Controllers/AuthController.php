<?php

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\User;
use App\Support\DeviceLock;
use App\Support\Sync\SyncRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        /** @var User $user */
        $user = Auth::user();
        $user->loadMissing('role');
        if ($refusal = DeviceLock::refusal($request, $user)) {
            return response()->json(['message' => $refusal, 'code' => 'device_not_approved'], 403);
        }
        if (! SyncRole::isMirror()) { // the online mirror never writes the users table
            $user->forceFill(['last_login' => now()])->save();
        }

        $token = $user->createToken($request->userAgent() ?? 'api-token')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->load('role'),
        ]);
    }

    // Dec 2026 — the desktop login screen's Server Settings: before a laptop
    // switches to another server address, someone allowed to change Server
    // Settings types their email and password, checked by THAT server (which
    // also proves the address is right). No token is created and the laptop
    // lock is not involved — this only answers "is this person allowed?".
    public function serverSettingsCheck(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::with('role')->where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => ['The email or password is incorrect.']]);
        }
        if ($user->status === 'Inactive') {
            throw ValidationException::withMessages(['email' => ['This user account is inactive.']]);
        }

        $permissions = $user->role?->permissions;
        $page = $permissions['modules']['setups']['server-settings'] ?? [];
        $allowed = ! $permissions || ! empty($permissions['fullAccess']) || ! empty($page['view']) || ! empty($page['edit']);
        if (! $allowed) {
            abort(403, "{$user->name} is not allowed to change Server Settings.");
        }

        return response()->json(['ok' => true, 'name' => $user->name]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    public function me(Request $request)
    {
        $user = $request->user()->load('role');
        // A laptop removed (or the lock switched on) after sign-in: sign out.
        if ($refusal = DeviceLock::refusal($request, $user)) {
            $user->currentAccessToken()->delete();

            return response()->json(['message' => $refusal, 'code' => 'device_not_approved'], 401);
        }

        return $user;
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:6'],
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        $user->forceFill(['password' => $data['new_password']])->save();
        $this->tellAdmins($user);

        return response()->noContent();
    }

    /**
     * A user changed their own password: every active admin (role with Full Access
     * or Administration > Users) gets a notification. The password itself is never sent.
     */
    private function tellAdmins(User $user): void
    {
        $admins = User::query()
            ->with('role')
            ->where('id', '!=', $user->id)
            ->get()
            ->filter(function (User $u) {
                $p = $u->role?->permissions ?? [];

                return ($u->status ?? 'Active') === 'Active'
                    && (! empty($p['fullAccess']) || ! empty($p['modules']['administration']['users']['view']));
            });

        foreach ($admins as $admin) {
            AppNotification::create([
                'user_id' => $admin->id,
                'category' => 'Alert',
                'title' => 'Password changed',
                'description' => "{$user->name} ({$user->email}) changed their password on ".now()->format('Y-m-d H:i').'.',
            ]);
        }
    }
}
