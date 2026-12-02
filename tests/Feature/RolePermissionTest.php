<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RolePermissionTest extends TestCase
{
    use RefreshDatabase;

    private function actingWith(array $modules, bool $fullAccess = false): User
    {
        $role = Role::create(['name' => 'R'.uniqid(), 'permissions' => ['fullAccess' => $fullAccess, 'modules' => $modules]]);
        $user = User::factory()->create(['role_id' => $role->id]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function grant(bool $view, bool $add, bool $edit, bool $delete): array
    {
        return ['view' => $view, 'add' => $add, 'edit' => $edit, 'delete' => $delete, 'custom' => []];
    }

    public function test_setup_page_needs_its_own_grant(): void
    {
        // Only Supplier (view + add); nothing for Doctor or Breed.
        $this->actingWith(['setups' => ['supplier' => $this->grant(true, true, false, false)]]);

        $id = $this->postJson('/api/suppliers', ['supplier_name' => 'Ali'])->assertCreated()->json('id');
        $this->putJson("/api/suppliers/{$id}", ['supplier_name' => 'Ali 2'])->assertForbidden();
        $this->deleteJson("/api/suppliers/{$id}")->assertForbidden();
        $this->postJson('/api/doctors', ['name' => 'Dr X'])->assertForbidden();
        $this->postJson('/api/breeds', ['name' => 'Sahiwal'])->assertForbidden();
        // Reading other lists stays open (forms need them).
        $this->getJson('/api/doctors')->assertOk();
    }

    public function test_slaughter_users_can_quick_add_breeds_but_not_delete_records_without_grant(): void
    {
        $this->actingWith(['slaughter' => ['slaughter' => $this->grant(true, true, true, false)]]);

        $this->postJson('/api/breeds', ['name' => 'Cholistani'])->assertCreated();
        $id = \Illuminate\Support\Facades\DB::table('slaughter_records')->insertGetId([
            'animal_code' => 'A-1', 'animal_sequence_number' => 1, 'slaughter_date' => '2026-12-01',
            'slaughter_operator' => 'op', 'processing_status' => 'In Progress',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deleteJson("/api/slaughter-records/{$id}")->assertForbidden();
        $this->assertDatabaseHas('slaughter_records', ['id' => $id]);
    }

    public function test_admin_pages_need_admin_grants(): void
    {
        $this->actingWith(['reports' => ['master-report' => $this->grant(true, false, false, false)]]);

        $this->postJson('/api/roles', ['name' => 'Hacker', 'permissions' => ['fullAccess' => true]])->assertForbidden();
        $this->postJson('/api/users', ['name' => 'X', 'username' => 'x', 'email' => 'x@x.test', 'password' => 'secret12'])
            ->assertForbidden();
    }

    public function test_own_profile_edit_cannot_change_role_or_status(): void
    {
        $admin = Role::create(['name' => 'Admin', 'permissions' => ['fullAccess' => true, 'modules' => []]]);
        $user = $this->actingWith([]);
        $roleId = $user->role_id;

        $this->putJson("/api/users/{$user->id}", [
            'name' => 'New Name', 'username' => $user->username ?? 'me', 'email' => $user->email,
            'role_id' => $admin->id, 'status' => 'Inactive',
        ])->assertOk();

        $fresh = $user->fresh();
        $this->assertSame('New Name', $fresh->name);
        $this->assertSame($roleId, $fresh->role_id);
        $this->assertNotSame('Inactive', $fresh->status);

        // Somebody else's profile: not allowed.
        $other = User::factory()->create();
        $this->putJson("/api/users/{$other->id}", ['name' => 'Y', 'username' => 'y', 'email' => $other->email])->assertForbidden();
    }

    public function test_full_access_and_no_role_can_do_everything(): void
    {
        $this->actingWith([], true);
        $this->postJson('/api/doctors', ['name' => 'Dr A'])->assertCreated();

        Sanctum::actingAs(User::factory()->create(['role_id' => null]));
        $this->postJson('/api/doctors', ['name' => 'Dr B'])->assertCreated();
    }
}
