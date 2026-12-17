<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SlaughterRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Client list 8-12-2026 point 16 — Target Carcass Count per supplier of a Slaughter ID. */
class SupplierCarcassTargetTest extends TestCase
{
    use RefreshDatabase;

    private function actingWith(array $permissions): void
    {
        $role = Role::create(['name' => 'R'.uniqid(), 'permissions' => $permissions]);
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id]));
    }

    private function slaughter(array $extra = []): int
    {
        return DB::table('slaughter_records')->insertGetId(array_merge([
            'animal_code' => 'SLT-T', 'animal_sequence_number' => 1, 'slaughter_date' => '2026-12-01',
            'slaughter_operator' => 'op', 'processing_status' => 'In Progress',
            'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    public function test_target_is_set_changed_and_cleared_per_supplier(): void
    {
        $this->actingWith(['fullAccess' => true, 'modules' => []]);
        $ali = $this->postJson('/api/suppliers', ['supplier_name' => 'Ali Ahmed'])->json('id');
        $naeem = $this->postJson('/api/suppliers', ['supplier_name' => 'Naeem'])->json('id');
        $other = $this->postJson('/api/suppliers', ['supplier_name' => 'Other'])->json('id');
        $id = $this->slaughter(['supplier_id' => $ali, 'supplier_ids' => json_encode([$ali, $naeem])]);

        $this->putJson("/api/slaughter-records/{$id}/supplier-target", ['supplier_id' => $ali, 'target' => 10])
            ->assertOk()->assertJsonPath("supplier_carcass_targets.{$ali}", 10);
        $this->putJson("/api/slaughter-records/{$id}/supplier-target", ['supplier_id' => $naeem, 'target' => 4])->assertOk();
        $this->putJson("/api/slaughter-records/{$id}/supplier-target", ['supplier_id' => $ali, 'target' => 12])
            ->assertOk()->assertJsonPath("supplier_carcass_targets.{$ali}", 12)->assertJsonPath("supplier_carcass_targets.{$naeem}", 4);
        $this->putJson("/api/slaughter-records/{$id}/supplier-target", ['supplier_id' => $ali, 'target' => null])
            ->assertOk()->assertJsonMissingPath("supplier_carcass_targets.{$ali}")->assertJsonPath("supplier_carcass_targets.{$naeem}", 4);

        // Whole numbers > 0 only; only suppliers of this Slaughter ID.
        $this->putJson("/api/slaughter-records/{$id}/supplier-target", ['supplier_id' => $naeem, 'target' => 0])->assertStatus(422);
        $this->putJson("/api/slaughter-records/{$id}/supplier-target", ['supplier_id' => $naeem, 'target' => 2.5])->assertStatus(422);
        $this->putJson("/api/slaughter-records/{$id}/supplier-target", ['supplier_id' => $other, 'target' => 3])->assertStatus(422);

        // An ordinary save of the slaughter does not wipe the targets.
        $this->putJson("/api/slaughter-records/{$id}", ['animal_code' => 'SLT-T', 'slaughter_date' => '2026-12-01', 'slaughter_operator' => 'op'])
            ->assertOk();
        $this->assertSame([(string) $naeem => 4], array_map('intval', SlaughterRecord::find($id)->supplier_carcass_targets));

        // Ended slaughter — reopen first.
        SlaughterRecord::whereKey($id)->update(['processing_status' => 'Completed']);
        $this->putJson("/api/slaughter-records/{$id}/supplier-target", ['supplier_id' => $naeem, 'target' => 5])->assertStatus(422);
    }

    public function test_needs_carcass_weight_add_or_edit(): void
    {
        $this->actingWith(['fullAccess' => true, 'modules' => []]);
        $ali = $this->postJson('/api/suppliers', ['supplier_name' => 'Ali Ahmed'])->json('id');
        $id = $this->slaughter(['supplier_id' => $ali]);

        $this->actingWith(['fullAccess' => false, 'modules' => ['carcass-weight' => ['carcass-weight' => ['view' => true]]]]);
        $this->putJson("/api/slaughter-records/{$id}/supplier-target", ['supplier_id' => $ali, 'target' => 10])->assertForbidden();
        $this->actingWith(['fullAccess' => false, 'modules' => ['carcass-weight' => ['carcass-weight' => ['add' => true]]]]);
        $this->putJson("/api/slaughter-records/{$id}/supplier-target", ['supplier_id' => $ali, 'target' => 10])->assertOk();
    }
}
