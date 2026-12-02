<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_changes_own_password_and_admins_are_told(): void
    {
        $adminRole = Role::create(['name' => 'Admin', 'permissions' => ['fullAccess' => true, 'modules' => []]]);
        $staffRole = Role::create(['name' => 'Data Entry Officer', 'permissions' => ['fullAccess' => false, 'modules' => []]]);
        $admin = User::factory()->create(['role_id' => $adminRole->id]);
        $other = User::factory()->create(['role_id' => $staffRole->id]);
        $user = User::factory()->create(['role_id' => $staffRole->id, 'password' => 'old-pass-1']);
        Sanctum::actingAs($user);

        $this->postJson('/api/change-password', ['current_password' => 'wrong', 'new_password' => 'new-pass-1'])
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->assertSame(0, AppNotification::count());

        $this->postJson('/api/change-password', ['current_password' => 'old-pass-1', 'new_password' => 'new-pass-1'])
            ->assertNoContent();

        $this->assertTrue(Hash::check('new-pass-1', $user->fresh()->password));
        $notes = AppNotification::all();
        $this->assertCount(1, $notes);
        $this->assertSame($admin->id, $notes[0]->user_id);
        $this->assertStringContainsString($user->email, $notes[0]->description);
        $this->assertStringNotContainsString('new-pass-1', $notes[0]->description);
        $this->assertSame(0, AppNotification::where('user_id', $other->id)->count());
    }
}
