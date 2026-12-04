<?php

namespace App\Support;

use App\Models\AppNotification;
use App\Models\User;
use App\Models\UserDevice;
use App\Support\Sync\SyncRole;
use Illuminate\Http\Request;

/**
 * Desktop app laptop lock. The desktop app sends the PC's id in X-Device-Id
 * (a hash of the Windows machine id) and its name in X-Device-Name; the web
 * app sends neither and is never checked.
 *
 * A user with device_lock on (and no Full Access) gets in on the desktop app
 * only from a laptop an administrator approved. A laptop seen for the first
 * time is written down as Pending and the administrators are told.
 */
class DeviceLock
{
    public const NOT_APPROVED = 'This laptop is not approved for your account yet. Ask an administrator to approve it (Administration > Users > Laptops).';

    /** Null when the user may go on; otherwise the message to show. */
    public static function refusal(Request $request, User $user): ?string
    {
        $deviceId = self::deviceId($request);
        if ($deviceId === null || ! self::appliesTo($user)) {
            return null;
        }

        $devices = UserDevice::where('user_id', $user->id)->where('device_id', $deviceId)->get();
        $device = $devices->firstWhere('status', 'Approved');
        if ($device) {
            if (! SyncRole::isMirror() && (! $device->last_seen_at || $device->last_seen_at->lt(now()->subHour()))) {
                $device->forceFill(['last_seen_at' => now()])->save();
            }

            return null;
        }

        if ($devices->isEmpty() && ! SyncRole::isMirror()) {
            UserDevice::create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'device_name' => self::deviceName($request),
                'status' => 'Pending',
                'last_seen_at' => now(),
            ]);
            self::tellAdmins($user, self::deviceName($request));
        }

        return self::NOT_APPROVED;
    }

    public static function appliesTo(User $user): bool
    {
        if (! $user->device_lock) {
            return false;
        }

        return empty($user->role?->permissions['fullAccess']);
    }

    private static function deviceId(Request $request): ?string
    {
        $id = trim((string) $request->header('X-Device-Id', ''));

        return preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id) ? $id : null;
    }

    private static function deviceName(Request $request): string
    {
        $name = trim(strip_tags((string) $request->header('X-Device-Name', '')));

        return mb_substr($name !== '' ? $name : 'Unknown laptop', 0, 120);
    }

    private static function tellAdmins(User $user, string $deviceName): void
    {
        $admins = User::query()
            ->with('role')
            ->where('id', '!=', $user->id)
            ->get()
            ->filter(function (User $u) {
                $p = $u->role?->permissions ?? [];

                return ($u->status ?? 'Active') === 'Active'
                    && (! empty($p['fullAccess']) || ! empty($p['modules']['administration']['users']['edit']));
            });

        foreach ($admins as $admin) {
            AppNotification::create([
                'user_id' => $admin->id,
                'category' => 'Alert',
                'title' => 'New laptop waiting for approval',
                'description' => "{$user->name} ({$user->email}) tried to sign in to the desktop app on \"{$deviceName}\" on ".now()->format('Y-m-d H:i').'. Approve it in Administration > Users > Laptops.',
            ]);
        }
    }
}
