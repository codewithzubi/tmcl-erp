<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Role;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeviceLockTest extends TestCase
{
    use RefreshDatabase;

    private const LAPTOP = ['X-Device-Id' => 'abcdef0123456789abcdef0123456789', 'X-Device-Name' => 'WEIGH-PC-1'];

    private function staff(bool $locked = true): User
    {
        $role = Role::create(['name' => 'Weigher', 'permissions' => ['fullAccess' => false, 'modules' => []]]);

        return User::factory()->create(['role_id' => $role->id, 'password' => 'pass-1234', 'device_lock' => $locked, 'username' => 'staff'.uniqid()]);
    }

    private function admin(): User
    {
        $role = Role::create(['name' => 'Admin', 'permissions' => ['fullAccess' => true, 'modules' => []]]);

        return User::factory()->create(['role_id' => $role->id, 'password' => 'pass-1234', 'device_lock' => true]);
    }

    public function test_new_laptop_is_refused_written_down_and_admins_told(): void
    {
        $admin = $this->admin();
        $user = $this->staff();

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'pass-1234'], self::LAPTOP)
            ->assertStatus(403)->assertJsonPath('code', 'device_not_approved');

        $device = UserDevice::sole();
        $this->assertSame('Pending', $device->status);
        $this->assertSame('WEIGH-PC-1', $device->device_name);
        $this->assertSame(1, AppNotification::where('user_id', $admin->id)->count());

        // Second try: still refused, no second row, no second notification.
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'pass-1234'], self::LAPTOP)->assertStatus(403);
        $this->assertSame(1, UserDevice::count());
        $this->assertSame(1, AppNotification::count());
    }

    public function test_approved_laptop_gets_in(): void
    {
        $admin = $this->admin();
        $user = $this->staff();
        $device = UserDevice::create(['user_id' => $user->id, 'device_id' => self::LAPTOP['X-Device-Id'], 'status' => 'Pending']);
        $asAdmin = ['Authorization' => 'Bearer '.$admin->createToken('t')->plainTextToken];

        $this->postJson("/api/users/{$user->id}/devices/{$device->id}/approve", [], $asAdmin)
            ->assertOk()->assertJsonPath('status', 'Approved');
        $this->getJson("/api/users/{$user->id}/devices", $asAdmin)->assertOk()->assertJsonCount(1);
        $this->assertSame($admin->id, $device->fresh()->approved_by);

        // Tests reuse one app: the admin request above switched the default guard.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'pass-1234'], self::LAPTOP)
            ->assertOk()->assertJsonStructure(['token']);
    }

    public function test_web_login_without_device_header_is_not_checked(): void
    {
        $user = $this->staff();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'pass-1234'])->assertOk();
        $this->assertSame(0, UserDevice::count());
    }

    public function test_lock_off_and_full_access_are_not_checked(): void
    {
        $free = $this->staff(false);
        $this->postJson('/api/login', ['email' => $free->email, 'password' => 'pass-1234'], self::LAPTOP)->assertOk();
        $admin = $this->admin();
        $this->postJson('/api/login', ['email' => $admin->email, 'password' => 'pass-1234'], self::LAPTOP)->assertOk();
        $this->assertSame(0, UserDevice::count());
    }

    public function test_removed_laptop_is_signed_out_on_me(): void
    {
        $user = $this->staff();
        UserDevice::create(['user_id' => $user->id, 'device_id' => self::LAPTOP['X-Device-Id'], 'status' => 'Approved']);
        $token = $user->createToken('t')->plainTextToken;
        $auth = self::LAPTOP + ['Authorization' => "Bearer {$token}"];

        $this->getJson('/api/me', $auth)->assertOk();

        UserDevice::query()->each(fn ($d) => $d->delete());
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me', $auth)->assertStatus(401)->assertJsonPath('code', 'device_not_approved');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_staff_without_users_edit_cannot_approve(): void
    {
        $user = $this->staff();
        $device = UserDevice::create(['user_id' => $user->id, 'device_id' => 'abcdef0123456789', 'status' => 'Pending']);
        Sanctum::actingAs($user);
        $this->postJson("/api/users/{$user->id}/devices/{$device->id}/approve")->assertStatus(403);
        $this->assertSame('Pending', $device->fresh()->status);
    }

    public function test_own_profile_edit_cannot_switch_the_lock_off(): void
    {
        $user = $this->staff();
        Sanctum::actingAs($user);
        $this->putJson("/api/users/{$user->id}", [
            'username' => $user->username, 'email' => $user->email, 'device_lock' => false,
        ])->assertOk();
        $this->assertTrue($user->fresh()->device_lock);
    }
}
