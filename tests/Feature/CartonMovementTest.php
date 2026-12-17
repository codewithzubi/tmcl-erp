<?php

namespace Tests\Feature;

use App\Models\BonelessCarton;
use App\Models\CartonMovement;
use App\Models\Container;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// 15 Dec 2026 — cartons: Boneless → storage → Loading → Exported.
class CartonMovementTest extends TestCase
{
    use RefreshDatabase;

    private int $containerId;

    private array $cartons = [];

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create([
            'role_id' => Role::create(['name' => 'Admin', 'permissions' => ['fullAccess' => true, 'modules' => []]])->id,
        ]));
        $slaughter = DB::table('slaughter_records')->insertGetId([
            'animal_code' => 'SLT-7', 'animal_sequence_number' => 7, 'slaughter_date' => '2026-12-03',
            'slaughter_operator' => 'op', 'processing_status' => 'Completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->containerId = Container::create(['name' => 'Container-ALI-15 Dec 2026-1', 'vendor' => 'ALI', 'container_date' => '2026-12-15', 'serial' => 1])->id;
        $this->postJson('/api/meat-transfer-entries', [
            'slaughter_record_id' => $slaughter, 'chiller_name' => 'Chiller 1', 'chiller_out_time' => '2026-12-15 09:00:00',
            'transaction_type' => 'Internal Transfer', 'transfer_department' => 'Boneless Frozen', 'quantity' => 500, 'container_id' => $this->containerId,
        ])->assertCreated();
        $b = $this->postJson('/api/boneless-batches', [
            'department' => 'Boneless Frozen', 'boneless_date' => '2026-12-15', 'container_id' => $this->containerId,
            'input_weight' => 300, 'default_tare' => 2.5,
        ])->assertCreated()->json();
        foreach ([27.5, 30, 26] as $i => $g) {
            $this->cartons[] = $this->postJson("/api/boneless-batches/{$b['id']}/cartons", ['gross_weight' => $g, 'tare_weight' => 2.5, 'lock' => $i < 2])->json('id');
        }
    }

    private function move(array $ids, string $to, ?string $storage = null)
    {
        return $this->postJson('/api/carton-moves', ['carton_ids' => $ids, 'to_location' => $to, 'to_storage' => $storage, 'moved_at' => '2026-12-14 10:00:00']);
    }

    public function test_cartons_move_through_storage_to_export_and_container_follows(): void
    {
        [$a, $b, $c] = $this->cartons;
        $this->move([$c], 'Blast Freezer', 'Blast Freezer 1')->assertStatus(409); // not locked
        $this->move([$a, $b], 'Blast Freezer', 'Blast Freezer 1')->assertOk()->assertJsonPath('moved', 2)->assertJsonPath('net_weight', 52.5);
        $this->move([$a], 'Blast Freezer', 'Blast Freezer 1')->assertStatus(409); // already there
        $this->move([$a], 'Freezer', 'Freezer 2')->assertOk();
        $this->move([$a, $b], 'Loading')->assertOk();

        $this->getJson('/api/carton-stock?location=Loading')->assertOk()->assertJsonCount(2)->assertJsonPath('0.batch_code', 'B-01');
        $this->assertSame(['Blast Freezer', 'Freezer', 'Loading'], CartonMovement::where('boneless_carton_id', $a)->orderBy('id')->pluck('to_location')->all());

        // Locked carton in storage: cannot be deleted; at Loading: cannot be unlocked.
        $this->deleteJson("/api/boneless-cartons/{$a}")->assertStatus(409);

        // Only cartons at Loading can be loaded into a shipment.
        $this->putJson("/api/boneless-cartons/{$c}", ['lock' => true])->assertOk();
        $this->postJson('/api/carton-shipments', ['carton_ids' => [$a, $c], 'loaded_at' => '2026-12-14 12:00:00'])->assertStatus(409);

        // Step 1 — Load: shipment SH-001 is "Loading", cartons are still at Loading.
        $ship = $this->postJson('/api/carton-shipments', [
            'carton_ids' => [$a, $b], 'loaded_at' => '2026-12-14 12:00:00', 'container_id' => $this->containerId,
            'export_mode' => 'Sea', 'mode_details' => ['sealNumber' => 'S-9'],
        ])->assertCreated()->assertJsonPath('code', 'SH-001')->assertJsonPath('status', 'Loading')
            ->assertJsonPath('carton_count', 2)->assertJsonPath('net_weight', '52.50')->json();
        $this->assertSame('Loading', BonelessCarton::find($a)->location);
        $this->postJson('/api/carton-shipments', ['carton_ids' => [$a], 'loaded_at' => '2026-12-14 12:00:00'])->assertStatus(409); // already loaded
        $this->move([$a], 'Freezer', 'Freezer 2')->assertStatus(409); // in a shipment

        // Take one off and put it back: totals follow the cartons.
        $this->deleteJson("/api/carton-shipments/{$ship['id']}/cartons/{$b}")->assertOk()
            ->assertJsonPath('carton_count', 1)->assertJsonPath('net_weight', '25.00');
        $this->postJson("/api/carton-shipments/{$ship['id']}/cartons", ['carton_ids' => [$b]])->assertOk()
            ->assertJsonPath('carton_count', 2)->assertJsonPath('net_weight', '52.50');
        $this->putJson("/api/carton-shipments/{$ship['id']}", ['consignee' => 'Al Noor'])->assertOk()->assertJsonPath('consignee', 'Al Noor');

        // Step 2 — Dispatch: shipment + its cartons Exported.
        $this->postJson("/api/carton-shipments/{$ship['id']}/dispatch", ['shipped_at' => '2026-12-14 13:00:00'])->assertOk()
            ->assertJsonPath('status', 'Exported')->assertJsonPath('carton_count', 2);
        $this->assertSame('Exported', BonelessCarton::find($a)->location);
        $this->postJson("/api/carton-shipments/{$ship['id']}/dispatch", ['shipped_at' => '2026-12-14 13:00:00'])->assertStatus(409);
        $this->deleteJson("/api/carton-shipments/{$ship['id']}/cartons/{$a}")->assertStatus(409); // dispatched = final
        $this->move([$a], 'Freezer', 'Freezer 2')->assertStatus(409); // exported
        $this->getJson("/api/carton-movements?shipment_id={$ship['id']}")->assertJsonCount(2);

        // Container: one carton not shipped yet → still Processing; all shipped → Exported.
        $this->assertSame('Processing', Container::find($this->containerId)->effectiveStatus());
        $this->move([$c], 'Loading')->assertOk();
        $two = $this->postJson('/api/carton-shipments', ['carton_ids' => [$c], 'loaded_at' => '2026-12-14 12:30:00'])->assertCreated()->assertJsonPath('code', 'SH-002')->json();
        $this->deleteJson("/api/carton-shipments/{$two['id']}")->assertNoContent(); // cancel: carton stays at Loading, free again
        $this->assertNull(BonelessCarton::find($c)->carton_shipment_id);
        $three = $this->postJson('/api/carton-shipments', ['carton_ids' => [$c], 'loaded_at' => '2026-12-14 12:40:00'])->assertCreated()->json();
        $this->assertSame('Processing', Container::find($this->containerId)->effectiveStatus()); // loaded, not dispatched yet
        $this->postJson("/api/carton-shipments/{$three['id']}/dispatch", ['shipped_at' => '2026-12-14 13:30:00'])->assertOk();
        $this->assertSame('Exported', Container::find($this->containerId)->effectiveStatus());

        $this->postJson('/api/boneless-batches', [
            'department' => 'Boneless Frozen', 'boneless_date' => '2026-12-15', 'container_id' => $this->containerId,
        ])->assertStatus(422); // Exported container takes no new Boneless ID
        $this->assertGreaterThanOrEqual(3, DB::table('event_logs')->where('module', 'Cartons')->count());
    }

    public function test_bad_target_and_permissions(): void
    {
        $this->postJson('/api/carton-moves', ['carton_ids' => [$this->cartons[0]], 'to_location' => 'Exported'])->assertStatus(422);

        Sanctum::actingAs(User::factory()->create(['role_id' => Role::create(['name' => 'Floor', 'permissions' => ['fullAccess' => false, 'modules' => [
            'boneless-processing' => ['boneless-processing' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => false]],
        ]]])->id]));
        $this->move([$this->cartons[0]], 'Freezer', 'Freezer 1')->assertOk();
        $this->postJson('/api/carton-shipments', ['carton_ids' => [$this->cartons[0]], 'loaded_at' => '2026-12-14 12:00:00'])->assertForbidden();
    }
}
