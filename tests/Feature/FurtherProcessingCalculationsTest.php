<?php

namespace Tests\Feature;

use App\Models\BonelessCarton;
use App\Models\CartonShipment;
use App\Models\Container;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// 15 Dec 2026 — Further Processing PDF: every calculation checked with real
// numbers (net = gross − tare, totals, container limits, shipment totals,
// stock reconciliation), the per-department IDs and the audit trail.
class FurtherProcessingCalculationsTest extends TestCase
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
            'animal_code' => 'SLT-9', 'animal_sequence_number' => 9, 'slaughter_date' => '2026-12-02',
            'slaughter_operator' => 'op', 'processing_status' => 'Completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->containerId = Container::create(['name' => 'Container-ALI-15 Dec 2026-1', 'vendor' => 'ALI', 'container_date' => '2026-12-15', 'serial' => 1])->id;
        // 1,000.50 kg into the container: 600.25 Boneless + 400.25 Boti.
        foreach ([['Boneless Frozen', 600.25], ['Boti', 400.25]] as [$dept, $kg]) {
            $this->postJson('/api/meat-transfer-entries', [
                'slaughter_record_id' => $this->slaughterId, 'chiller_name' => 'Chiller 1', 'chiller_out_time' => '2026-12-15 09:00:00',
                'transaction_type' => 'Internal Transfer', 'transfer_department' => $dept, 'quantity' => $kg, 'container_id' => $this->containerId,
            ])->assertCreated();
        }
    }

    private function id(string $department, float $input, array $extra = [])
    {
        return $this->postJson('/api/boneless-batches', $extra + [
            'department' => $department, 'boneless_date' => '2026-12-15', 'container_id' => $this->containerId,
            'input_weight' => $input, 'cut_type' => 'Striploin',
        ]);
    }

    private function carton(int $batchId, float $gross, float $tare, bool $lock = true)
    {
        return $this->postJson("/api/boneless-batches/{$batchId}/cartons", ['gross_weight' => $gross, 'tare_weight' => $tare, 'lock' => $lock]);
    }

    public function test_net_weight_is_gross_minus_tare_to_two_decimals(): void
    {
        $b = $this->id('Boneless Frozen', 300)->assertCreated()->json();
        $cases = [[27.35, 2.5, '24.85'], [25.005, 2.5, '22.51'], [30, 0, '30.00'], [10.1, 2.45, '7.65'], [2.6, 2.5, '0.10']];
        foreach ($cases as [$gross, $tare, $net]) {
            $this->carton($b['id'], $gross, $tare)->assertCreated()->assertJsonPath('net_weight', $net);
        }
        // Gross not above tare → refused.
        $this->carton($b['id'], 2.5, 2.5)->assertStatus(422);
        $this->carton($b['id'], 2.0, 2.5)->assertStatus(422);

        // Totals = sum of the cartons, exactly.
        $this->assertSame(85.11, round((float) BonelessCarton::where('boneless_batch_id', $b['id'])->sum('net_weight'), 2));
        $this->assertSame(5, BonelessCarton::where('boneless_batch_id', $b['id'])->count());
        // Yield of this ID = 85.11 ÷ 300 × 100 = 28.37 % (the screens use the same formula).
        $this->assertSame(28.37, round(85.11 / 300 * 100, 2));

        // Change after unlock: net follows, history keeps both values.
        $first = BonelessCarton::where('boneless_batch_id', $b['id'])->orderBy('serial')->first();
        $this->putJson("/api/boneless-cartons/{$first->id}", ['gross_weight' => 28])->assertStatus(409); // locked
        $first->update(['locked' => false]);
        $this->putJson("/api/boneless-cartons/{$first->id}", ['gross_weight' => 28, 'tare_weight' => 2.75])->assertOk()->assertJsonPath('net_weight', '25.25');
        $history = BonelessCarton::find($first->id)->weight_history;
        $this->assertCount(2, $history);
        $this->assertEquals(24.85, $history[0]['net']);
        $this->assertEquals(25.25, $history[1]['net']);
        $this->assertTrue(DB::table('event_logs')->where('action', 'Update')->where('new_value', 'like', '%net 24.85 → 25.25 kg%')->exists());
    }

    public function test_each_screen_takes_only_its_own_departments_meat_and_cannot_overdraw(): void
    {
        // Container: 600.25 kg sent to Boneless Frozen, 400.25 kg to Boti, nothing to MAP.
        $b = $this->id('Boneless Frozen', 600.25)->assertCreated()->json();
        $this->id('Boneless Cooked', 0.02)->assertStatus(422)->assertJsonValidationErrors('input_weight'); // Boneless pool used up
        $t = $this->id('Boti', 400.25)->assertCreated()->json();
        $this->id('Boti', 0.02)->assertStatus(422);
        $this->id('MAP', 0.02)->assertStatus(422); // no meat was sent to MAP
        $this->id('MAP', 0)->assertCreated();
        $this->id('Boti', 500)->assertStatus(422); // Boneless meat is not Boti's

        // Editing an ID: its own input does not count against itself.
        $this->putJson("/api/boneless-batches/{$b['id']}", ['input_weight' => 600.25])->assertOk();
        $this->putJson("/api/boneless-batches/{$b['id']}", ['input_weight' => 600.30])->assertStatus(422);
        $this->putJson("/api/boneless-batches/{$t['id']}", ['input_weight' => 300])->assertOk();
        $this->id('Boti', 100.25)->assertCreated(); // 100.25 freed on Boti
        $this->id('Boti', 0.02)->assertStatus(422);
    }

    public function test_each_department_has_its_own_id_series_and_only_boneless_has_cut_type(): void
    {
        $this->id('Boneless Frozen', 10)->assertCreated()->assertJsonPath('code', 'B-01')->assertJsonPath('cut_type', 'Striploin');
        $this->id('Boneless Cooked', 10)->assertCreated()->assertJsonPath('code', 'B-02');
        $bt = $this->id('Boti', 10)->assertCreated()->assertJsonPath('code', 'BT-01')->assertJsonPath('cut_type', null)->json();
        $this->id('Boti', 10)->assertCreated()->assertJsonPath('code', 'BT-02');
        $this->id('MAP', 0)->assertCreated()->assertJsonPath('code', 'MAP-01');
        $this->id('Vacuum Carcass', 0)->assertCreated()->assertJsonPath('code', 'VC-01');
        $this->id('Frozen Carcass', 0)->assertCreated()->assertJsonPath('code', 'FC-01');
        $this->id('Boneless Vacuum', 10)->assertCreated()->assertJsonPath('code', 'B-03');

        // Boti carton: code from its ID, no cut type, same net formula.
        $this->carton($bt['id'], 12.4, 0.4)->assertCreated()->assertJsonPath('carton_code', 'BT-01-001')
            ->assertJsonPath('cut_type', null)->assertJsonPath('net_weight', '12.00');
        // An ID cannot move to another screen's department.
        $this->putJson("/api/boneless-batches/{$bt['id']}", ['department' => 'MAP'])->assertStatus(422);
        // Lists per screen.
        $this->getJson('/api/boneless-batches?group=boti')->assertOk()->assertJsonCount(2);
        $this->getJson('/api/boneless-batches?group=boneless')->assertOk()->assertJsonCount(3);
    }

    public function test_each_screen_needs_its_own_permission(): void
    {
        $b = $this->id('Boneless Frozen', 10)->assertCreated()->json();
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::create(['name' => 'Boti only', 'permissions' => ['fullAccess' => false, 'modules' => [
            'boti-processing' => ['boti-processing' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => false]],
        ]]])->id]));
        $this->id('Boti', 10)->assertCreated()->assertJsonPath('code', 'BT-01');
        $this->id('Boneless Frozen', 10)->assertForbidden();
        $this->putJson("/api/boneless-batches/{$b['id']}", ['consignee' => 'X'])->assertForbidden();
        $this->carton($b['id'], 20, 2)->assertForbidden();
    }

    public function test_every_changed_field_is_logged_old_to_new(): void
    {
        $b = $this->id('Boneless Frozen', 100, ['consignee' => 'Al Noor', 'destination' => 'Dubai'])->assertCreated()->json();
        $this->carton($b['id'], 22, 2)->assertCreated();
        $this->putJson("/api/boneless-batches/{$b['id']}", ['consignee' => 'Al Safa', 'destination' => 'Riyadh', 'cut_type' => 'Topside'])->assertOk();

        $log = DB::table('event_logs')->where('screen', 'Boneless ID')->where('action', 'Update')->value('new_value');
        $this->assertStringContainsString('consignee: Al Noor → Al Safa', $log);
        $this->assertStringContainsString('destination: Dubai → Riyadh', $log);
        $this->assertStringContainsString('cut type: Striploin → Topside', $log);
        // The cut type change reached the carton (so its tag prints the new one).
        $this->assertSame('Topside', BonelessCarton::where('boneless_batch_id', $b['id'])->value('cut_type'));
    }

    public function test_shipment_totals_and_stock_reconcile(): void
    {
        $b = $this->id('Boneless Frozen', 300)->assertCreated()->json();
        $ids = [];
        foreach ([[27.35, 2.5], [26.1, 2.5], [25.55, 2.5], [24.0, 2.5]] as [$g, $t]) {
            $ids[] = $this->carton($b['id'], $g, $t)->assertCreated()->json('id');
        }
        // nets: 24.85 + 23.60 + 23.05 + 21.50 = 93.00
        $move = fn (array $c, string $to, ?string $unit = null) => $this->postJson('/api/carton-moves', array_filter([
            'carton_ids' => $c, 'to_location' => $to, 'to_storage' => $unit, 'moved_at' => '2026-12-15 10:00:00',
        ]));
        $move([$ids[0], $ids[1], $ids[2]], 'Freezer', 'Freezer 1')->assertOk();
        $move([$ids[0], $ids[1]], 'Loading')->assertOk();

        // Stock per place = all cartons, none twice: Boneless 1, Freezer 1, Loading 2.
        $stock = collect($this->getJson('/api/carton-stock')->assertOk()->json());
        $this->assertCount(4, $stock);
        $this->assertSame(4, $stock->pluck('id')->unique()->count());
        $by = $stock->groupBy('location')->map(fn ($g) => [count($g), round($g->sum(fn ($c) => (float) $c['net_weight']), 2)]);
        $this->assertSame([1, 21.5], $by['Boneless']);
        $this->assertSame([1, 23.05], $by['Freezer']);
        $this->assertSame([2, 48.45], $by['Loading']);
        $this->assertSame(93.0, round($by->sum(fn ($v) => $v[1]), 2));

        // Load → totals from the cartons; dispatch → Exported, same totals.
        $ship = $this->postJson('/api/carton-shipments', ['carton_ids' => [$ids[0], $ids[1]], 'loaded_at' => '2026-12-15 11:00:00'])
            ->assertCreated()->assertJsonPath('carton_count', 2)->assertJsonPath('net_weight', '48.45')->json();
        $move([$ids[2]], 'Loading')->assertOk();
        $this->postJson("/api/carton-shipments/{$ship['id']}/cartons", ['carton_ids' => [$ids[2]]])->assertOk()
            ->assertJsonPath('carton_count', 3)->assertJsonPath('net_weight', '71.50');
        $this->postJson("/api/carton-shipments/{$ship['id']}/dispatch", ['shipped_at' => '2026-12-15 12:00:00'])->assertOk()
            ->assertJsonPath('status', 'Exported')->assertJsonPath('net_weight', '71.50');

        $this->assertSame(3, BonelessCarton::where('location', 'Exported')->count());
        $this->assertSame(71.5, round((float) BonelessCarton::where('location', 'Exported')->sum('net_weight'), 2));
        $this->assertSame(71.5, (float) CartonShipment::find($ship['id'])->net_weight);
        // Every carton's moves end where the carton is now.
        foreach ($ids as $cid) {
            $last = DB::table('carton_movements')->where('boneless_carton_id', $cid)->orderByDesc('id')->value('to_location');
            $this->assertSame(BonelessCarton::find($cid)->location, $last ?? 'Boneless');
        }
        // Container not finished while one carton is still in Boneless.
        $this->assertSame('Processing', Container::find($this->containerId)->effectiveStatus());
    }
}
