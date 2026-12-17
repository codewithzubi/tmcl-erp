<?php

namespace Tests\Feature;

use App\Models\Container;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// 15 Dec 2026 — Further Processing PDF: planned weight per container and
// three statuses (Pending / Processing / Exported) that follow the meat,
// unless an authorised user sets one by hand.
class ContainerStatusTest extends TestCase
{
    use RefreshDatabase;

    private int $slaughterId;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create([
            'role_id' => Role::create(['name' => 'Admin', 'permissions' => ['fullAccess' => true, 'modules' => []]])->id,
        ]));
        $this->slaughterId = DB::table('slaughter_records')->insertGetId([
            'animal_code' => 'SLT-1', 'animal_sequence_number' => 1, 'slaughter_date' => '2026-12-03',
            'slaughter_operator' => 'op', 'processing_status' => 'Completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function transfer(int $containerId, float $kg)
    {
        return $this->postJson('/api/meat-transfer-entries', [
            'slaughter_record_id' => $this->slaughterId, 'chiller_name' => 'Chiller 1', 'chiller_out_time' => '2026-12-15 10:00:00', 'transaction_type' => 'Further Processing', 'transfer_department' => 'Boneless',
            'quantity' => $kg, 'container_id' => $containerId,
        ]);
    }

    public function test_generate_with_planned_weight_and_status_follows_the_meat(): void
    {
        $made = $this->postJson('/api/containers/generate', [
            'vendor' => 'ali', 'container_date' => '2026-12-15', 'count' => 2, 'start_serial' => 1, 'planned_weight' => 2000,
        ])->assertCreated()->json();
        $this->assertSame('2000.00', $made[0]['planned_weight']);
        $this->assertNull($made[0]['status'] ?? null);
        $c = Container::find($made[0]['id']);
        $this->assertSame('Pending', $c->effectiveStatus());

        $this->transfer($c->id, 1500)->assertCreated();
        $this->assertSame('Processing', $c->fresh()->effectiveStatus());

        $this->postJson('/api/export-entries', [
            'slaughter_record_id' => $this->slaughterId, 'export_quantity' => 1500, 'container_id' => $c->id, 'export_mode' => 'Sea', 'chiller_out_time' => '2026-12-15 11:00:00', 'export_date_time' => '2026-12-15 11:00:00',
        ])->assertSuccessful();
        $this->assertSame('Exported', $c->fresh()->effectiveStatus());

        // An Exported container takes no more meat.
        $this->transfer($c->id, 10)->assertStatus(422)->assertJsonValidationErrors('container_id');
    }

    public function test_authorised_user_sets_planned_weight_and_status_by_hand(): void
    {
        $c = Container::create(['name' => 'Container-ALI-15 Dec 2026-1', 'vendor' => 'ALI', 'container_date' => '2026-12-15', 'serial' => 1]);

        $this->putJson("/api/containers/{$c->id}", ['planned_weight' => 1800, 'status' => 'Exported'])->assertOk()
            ->assertJsonPath('status', 'Exported')->assertJsonPath('planned_weight', '1800.00');
        $this->assertNotNull($c->fresh()->closed_at);
        $this->transfer($c->id, 10)->assertStatus(422);

        // Back to Automatic: empty → Pending, takes meat again.
        $this->putJson("/api/containers/{$c->id}", ['status' => null])->assertOk()->assertJsonPath('status', null);
        $this->assertSame('Pending', $c->fresh()->effectiveStatus());
        $this->transfer($c->id, 10)->assertCreated();
        $this->assertDatabaseHas('event_logs', ['module' => 'Container Management', 'action' => 'Update']);

        $this->putJson("/api/containers/{$c->id}", ['status' => 'Open'])->assertStatus(422);
        $this->putJson("/api/containers/{$c->id}", ['planned_weight' => -5])->assertStatus(422);
    }

    public function test_user_without_edit_permission_cannot_change_a_container(): void
    {
        $c = Container::create(['name' => 'Container-ALI-15 Dec 2026-2', 'vendor' => 'ALI', 'container_date' => '2026-12-15', 'serial' => 2]);
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::create(['name' => 'Viewer', 'permissions' => ['fullAccess' => false, 'modules' => [
            'containers' => ['containers' => ['view' => true, 'add' => false, 'edit' => false, 'delete' => false]],
        ]]])->id]));
        $this->putJson("/api/containers/{$c->id}", ['status' => 'Exported'])->assertForbidden();
        $this->assertNull($c->fresh()->status);
    }
}
