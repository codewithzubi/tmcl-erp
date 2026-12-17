<?php

namespace Tests\Feature;

use App\Models\BonelessCarton;
use App\Models\Container;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// 15 Dec 2026 — Further Processing PDF, Boneless IDs and cartons.
class BonelessBatchTest extends TestCase
{
    use RefreshDatabase;

    private int $containerId;

    private int $slaughterId;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create([
            'role_id' => Role::create(['name' => 'Admin', 'permissions' => ['fullAccess' => true, 'modules' => []]])->id,
        ]));
        $this->slaughterId = DB::table('slaughter_records')->insertGetId([
            'animal_code' => 'SLT-7', 'animal_sequence_number' => 7, 'slaughter_date' => '2026-12-03',
            'slaughter_operator' => 'op', 'processing_status' => 'Completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->containerId = Container::create(['name' => 'Container-ALI-15 Dec 2026-1', 'vendor' => 'ALI', 'container_date' => '2026-12-15', 'serial' => 1])->id;
        $this->postJson('/api/meat-transfer-entries', [
            'slaughter_record_id' => $this->slaughterId, 'chiller_name' => 'Chiller 1', 'chiller_out_time' => '2026-12-15 09:00:00',
            'transaction_type' => 'Internal Transfer', 'transfer_department' => 'Boneless Frozen', 'quantity' => 500, 'container_id' => $this->containerId,
        ])->assertCreated();
    }

    private function batch(array $extra = [])
    {
        return $this->postJson('/api/boneless-batches', $extra + [
            'department' => 'Boneless Frozen', 'boneless_date' => '2026-12-15', 'container_id' => $this->containerId,
            'cut_type' => 'Topside', 'product_name' => 'Frozen Beef', 'slaughter_record_ids' => [$this->slaughterId],
            'input_weight' => 300, 'default_tare' => 2.5,
        ]);
    }

    public function test_boneless_ids_count_up_and_cartons_get_net_weight_and_codes(): void
    {
        $b1 = $this->batch()->assertCreated()->assertJsonPath('code', 'B-01')->assertJsonPath('slaughter_date', '2026-12-03')->json();
        $this->batch(['input_weight' => 100])->assertCreated()->assertJsonPath('code', 'B-02');

        $c1 = $this->postJson("/api/boneless-batches/{$b1['id']}/cartons", ['gross_weight' => 27.5, 'tare_weight' => 2.5])
            ->assertCreated()->assertJsonPath('carton_code', 'B-01-001')->assertJsonPath('net_weight', '25.00')
            ->assertJsonPath('cut_type', 'Topside')->json();
        $this->postJson("/api/boneless-batches/{$b1['id']}/cartons", ['gross_weight' => 30, 'tare_weight' => 2.5, 'lock' => true])
            ->assertCreated()->assertJsonPath('carton_code', 'B-01-002')->assertJsonPath('locked', true);
        $this->postJson("/api/boneless-batches/{$b1['id']}/cartons", ['gross_weight' => 2, 'tare_weight' => 2.5])->assertStatus(422);

        // Cut type changed on the Boneless ID → its cartons follow.
        $this->putJson("/api/boneless-batches/{$b1['id']}", ['cut_type' => 'Silverside'])->assertOk();
        $this->assertSame(['Silverside', 'Silverside'], BonelessCarton::orderBy('serial')->pluck('cut_type')->all());

        // Unlocked carton: weight may change, history keeps the first one.
        $this->putJson("/api/boneless-cartons/{$c1['id']}", ['gross_weight' => 28.1])->assertOk()->assertJsonPath('net_weight', '25.60');
        $this->assertSame(['Weighed', 'Changed'], array_column(BonelessCarton::find($c1['id'])->weight_history, 'action'));
    }

    public function test_input_weight_cannot_be_more_than_the_container_has(): void
    {
        $this->batch(['input_weight' => 400])->assertCreated();
        $this->batch(['input_weight' => 150])->assertStatus(422)->assertJsonValidationErrors('input_weight');
        $this->batch(['input_weight' => 100])->assertCreated();
    }

    public function test_locked_carton_needs_an_authorised_unlock_before_its_weight_changes(): void
    {
        $b = $this->batch()->json();
        $c = $this->postJson("/api/boneless-batches/{$b['id']}/cartons", ['gross_weight' => 22.5, 'tare_weight' => 2.5, 'lock' => true])->json();
        $this->putJson("/api/boneless-cartons/{$c['id']}", ['gross_weight' => 25])->assertStatus(409);
        $this->deleteJson("/api/boneless-cartons/{$c['id']}")->assertStatus(409);
        $this->deleteJson("/api/boneless-batches/{$b['id']}")->assertStatus(409);

        $role = fn (array $custom) => Role::create(['name' => 'R'.count($custom).uniqid(), 'permissions' => ['fullAccess' => false, 'modules' => [
            'boneless-processing' => ['boneless-processing' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => false, 'custom' => $custom]],
        ]]])->id;
        User::factory()->create(['email' => 'no@test.local', 'password' => Hash::make('pw-no'), 'role_id' => $role([])]);
        User::factory()->create(['email' => 'yes@test.local', 'password' => Hash::make('pw-yes'), 'role_id' => $role(['unlock-carton' => true])]);

        $this->postJson("/api/boneless-cartons/{$c['id']}/unlock", ['authorizer_email' => 'no@test.local', 'authorizer_password' => 'pw-no', 'reason' => 'scale slipped'])->assertForbidden();
        $this->postJson("/api/boneless-cartons/{$c['id']}/unlock", ['authorizer_email' => 'yes@test.local', 'authorizer_password' => 'pw-yes', 'reason' => 'scale slipped'])
            ->assertOk()->assertJsonPath('locked', false);
        $this->putJson("/api/boneless-cartons/{$c['id']}", ['gross_weight' => 25, 'lock' => true])->assertOk()
            ->assertJsonPath('net_weight', '22.50')->assertJsonPath('locked', true);
        $history = BonelessCarton::find($c['id'])->weight_history;
        $this->assertSame(['Weighed', 'Unlocked', 'Changed'], array_column($history, 'action'));
        $this->assertSame(20.0, (float) $history[0]['net']);
        $this->assertDatabaseHas('event_logs', ['module' => 'Boneless', 'action' => 'Update']);
    }

    public function test_exported_container_and_role_without_add_are_refused(): void
    {
        Container::find($this->containerId)->update(['status' => 'Exported']);
        $this->batch()->assertStatus(422)->assertJsonValidationErrors('container_id');
        Container::find($this->containerId)->update(['status' => null]);
        $b = $this->batch()->json();

        Sanctum::actingAs(User::factory()->create(['role_id' => Role::create(['name' => 'Viewer', 'permissions' => ['fullAccess' => false, 'modules' => [
            'boneless-processing' => ['boneless-processing' => ['view' => true, 'add' => false, 'edit' => true, 'delete' => false]],
        ]]])->id]));
        $this->postJson("/api/boneless-batches/{$b['id']}/cartons", ['gross_weight' => 20, 'tare_weight' => 2])->assertForbidden();
        $this->batch()->assertForbidden();
    }
}
