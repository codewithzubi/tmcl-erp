<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-side check of the Roles permission matrix for saves, edits and
 * deletes, so a hidden button is not the only thing standing between a user
 * and data they may not change. Reads stay open (many screens need lists of
 * other modules, e.g. Slaughter needs suppliers).
 *
 * Same rules as the apps: a user without a role, or a role with Full Access,
 * may do everything. A resource below can be owned by several pages; the
 * action is allowed if ANY of them grants it. Resources not listed are not
 * checked here (production data written from several screens).
 */
class CheckRolePermission
{
    // first path segment after /api/ => [[module, page], ...]
    private const OWNERS = [
        'roles' => [['administration', 'roles']],
        'users' => [['administration', 'users']],
        // System settings are changed on Setups > Day Start Time.
        'settings' => [['setups', 'day-start-time']],
        'event-logs' => [['administration', 'event-logs']],

        'suppliers' => [['setups', 'supplier'], ['setups', 'master-upload']],
        'supplier-attachments' => [['setups', 'supplier']],
        'customers' => [['setups', 'customer'], ['setups', 'master-upload']],
        'customer-attachments' => [['setups', 'customer']],
        'doctors' => [['setups', 'doctor'], ['setups', 'master-upload']],
        'meat-checkers' => [['setups', 'meat-checker'], ['setups', 'master-upload']],
        'extra-materials' => [['setups', 'extra-material'], ['setups', 'master-upload']],
        'packaging-materials' => [['setups', 'packaging-material'], ['setups', 'master-upload']],
        'offal-collectors' => [['setups', 'offal-collector'], ['setups', 'master-upload']],
        // Also added from inside the Slaughter form (quick add).
        'breeds' => [['setups', 'breed'], ['setups', 'master-upload'], ['slaughter', 'slaughter']],
        'species' => [['setups', 'specie'], ['setups', 'master-upload'], ['slaughter', 'slaughter']],
        'genders' => [['setups', 'gender'], ['setups', 'master-upload'], ['slaughter', 'slaughter']],
        'containers' => [['containers', 'containers']],
    ];

    // Only Delete is checked for these (they are created and changed from
    // several screens); deleting is where data is lost.
    private const DELETE_OWNERS = [
        'slaughter-records' => [['slaughter', 'slaughter']],
        'carcass-weight-records' => [['carcass-weight', 'carcass-weight']],
        'meat-transfer-entries' => [['meat-transfer', 'meat-transfer']],
        'boneless-processing-records' => [['boneless-processing', 'boneless-processing']],
        'boti-processing-records' => [['boti-processing', 'boti-processing']],
        'slaughtering-report-entries' => [['reports', 'slaughtering-report']],
        'loading-report-entries' => [['reports', 'loading-report']],
        'deboning-report-entries' => [['reports', 'deboning-report']],
    ];

    // POST to a sub-action (approve, lock, merge, generate, ...) changes a record.
    private const CREATE_ROUTES = ['containers/generate'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $permissions = $request->user()?->role?->permissions;
        if (! is_array($permissions) || ! empty($permissions['fullAccess'])) {
            return $next($request);
        }

        $segments = explode('/', trim(preg_replace('#^api/#', '', $request->path()), '/'));
        $resource = $segments[0] ?? '';
        $action = $this->action($request, $segments);

        $owners = self::OWNERS[$resource] ?? ($action === 'delete' ? (self::DELETE_OWNERS[$resource] ?? null) : null);
        if ($owners === null) {
            return $next($request);
        }

        foreach ($owners as [$module, $page]) {
            if (! empty($permissions['modules'][$module][$page][$action])) {
                return $next($request);
            }
        }

        // Everyone may edit their own profile (Edit Profile), but only the
        // harmless fields: UserController drops role, status, department and
        // password for such a request (password goes through /change-password).
        // Only PUT users/{ownId} itself — never users/{ownId}/devices/… (a user
        // must not approve their own laptop).
        if ($resource === 'users' && $action === 'edit' && count($segments) === 2
            && $request->isMethod('PUT') && $segments[1] === (string) $request->user()->id) {
            $request->attributes->set('own_profile_only', true);

            return $next($request);
        }

        return response()->json([
            'message' => 'Your role does not have permission to '.['add' => 'add', 'edit' => 'change', 'delete' => 'delete'][$action].' this. Ask an administrator.',
        ], 403);
    }

    private function action(Request $request, array $segments): string
    {
        if ($request->isMethod('DELETE')) {
            return 'delete';
        }
        if ($request->isMethod('POST')) {
            $path = implode('/', $segments);

            return count($segments) === 1 || in_array($path, self::CREATE_ROUTES, true) ? 'add' : 'edit';
        }

        return 'edit';
    }
}
