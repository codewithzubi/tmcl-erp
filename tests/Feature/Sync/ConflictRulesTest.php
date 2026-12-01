<?php

namespace Tests\Feature\Sync;

use App\Models\Doctor;
use App\Models\SyncOutboxLine;
use App\Models\User;
use App\Support\Sync\SyncApplier;
use App\Support\Sync\SyncBatch;
use App\Support\Sync\SyncGroup;
use App\Support\Sync\SyncRowTimes;
use App\Support\Sync\SyncState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Phase 4: the later change wins per field, deletes win, counters add up, saves stay whole. */
class ConflictRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sync.key' => 'test-key', 'sync.id_offset' => 1]);
    }

    private function line(int $lineId, int $id, array $fields, string $at, ?array $columns = null, ?string $group = null): array
    {
        return [
            'id' => $lineId, 'table_name' => 'doctors', 'record_id' => $id, 'operation' => 'upsert',
            'payload' => $fields + ['id' => $id, 'doctor_code' => "DOC-{$id}", 'name' => "Dr {$id}", 'phone_no' => null,
                'created_at' => '2026-11-28 09:00:00', 'updated_at' => '2026-11-28 09:00:00'],
            'changed_columns' => $columns, 'changed_at' => $at, 'group_id' => $group,
        ];
    }

    private function dispatch(string $number): array
    {
        return ['dispatch_number' => $number, 'carton_id' => 3, 'shipment_id' => 1, 'lot_id' => 1, 'quantity' => 1,
            'total_weight_kg' => 20, 'dispatch_time' => '2026-11-28 10:00:00', 'dispatch_officer' => 'op'];
    }

    private function apply(array $lines, string $origin): int
    {
        return DB::transaction(fn () => SyncApplier::applyBatch($lines, [], $origin));
    }

    private function syncLogs(): array
    {
        return DB::table('event_logs')->where('module', 'Sync')->pluck('new_value')->all();
    }

    // ---- the later change wins, per field ----------------------------------------

    public function test_different_fields_changed_on_both_sides_are_both_kept(): void
    {
        config(['sync.role' => 'hub']);
        $this->apply([$this->line(1, 7, [], '2026-11-28 10:00:00.000000')], 'factory');
        // web changes the phone at 10:00:30
        Doctor::findOrFail(7)->update(['phone_no' => '0321-2222222']);
        // the factory changed the name at 10:00:10 (before the web save, arriving after it)
        $this->apply([$this->line(2, 7, ['name' => 'Dr Renamed'], '2026-11-28 10:00:10.000000', ['name'])], 'factory');

        $row = DB::table('doctors')->where('id', 7)->first();
        $this->assertSame('Dr Renamed', $row->name);
        $this->assertSame('0321-2222222', $row->phone_no);
        $this->assertSame([], $this->syncLogs());
    }

    public function test_same_field_earlier_change_from_the_other_side_loses_and_is_logged(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        $this->apply([$this->line(1, 7, [], '2026-11-28 10:00:00.000000')], 'hub');
        SyncRowTimes::touch('doctors', 7, ['phone_no'], '2026-11-28 10:00:47.000000');
        DB::table('doctors')->where('id', 7)->update(['phone_no' => '0321-2222222']); // sync: recorded (test)

        $this->apply([$this->line(2, 7, ['phone_no' => '0300-1111111'], '2026-11-28 10:00:12.000000', ['phone_no'])], 'hub');

        $this->assertSame('0321-2222222', DB::table('doctors')->where('id', 7)->value('phone_no'));
        $this->assertStringContainsString('phone_no: kept "0321-2222222", not "0300-1111111"', $this->syncLogs()[0]);
    }

    public function test_same_field_later_change_from_the_other_side_wins(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        $this->apply([$this->line(1, 7, ['phone_no' => 'old'], '2026-11-28 10:00:00.000000')], 'hub');

        $this->apply([$this->line(2, 7, ['phone_no' => 'new'], '2026-11-28 10:05:00.000000', ['phone_no'])], 'hub');

        $this->assertSame('new', DB::table('doctors')->where('id', 7)->value('phone_no'));
    }

    public function test_same_moment_the_factory_wins_on_both_sides(): void
    {
        $at = '2026-11-28 10:00:00.500000';

        // on the hub: the web value is there, the factory's line arrives → factory wins
        config(['sync.role' => 'hub']);
        $this->apply([$this->line(1, 7, ['phone_no' => 'web'], '2026-11-28 09:00:00.000000')], 'factory');
        SyncRowTimes::touch('doctors', 7, ['phone_no'], $at);
        $this->apply([$this->line(2, 7, ['phone_no' => 'factory'], $at, ['phone_no'])], 'factory');
        $this->assertSame('factory', DB::table('doctors')->where('id', 7)->value('phone_no'));

        // on the factory: its own value is there, the web's line arrives → factory keeps its value
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        $this->apply([$this->line(3, 7, ['phone_no' => 'web'], $at, ['phone_no'])], 'hub');
        $this->assertSame('factory', DB::table('doctors')->where('id', 7)->value('phone_no'));
    }

    public function test_a_local_save_records_only_the_changed_fields(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        $doctor = Doctor::create(['doctor_code' => 'DOC-0001', 'name' => 'Dr A']);
        DB::table('sync_outbox')->delete(); // sync: recorded (test)

        $doctor->update(['phone_no' => '0300']);
        $doctor->update(['phone_no' => '0300']); // no real change: no line

        $lines = SyncOutboxLine::all();
        $this->assertCount(1, $lines);
        $changed = json_decode($lines[0]->changed_columns, true);
        $this->assertContains('phone_no', $changed);
        $this->assertNotContains('name', $changed); // unchanged fields are not sent
        $this->assertArrayHasKey('phone_no', SyncRowTimes::get('doctors', $doctor->id));
    }

    // ---- deletes ------------------------------------------------------------------

    public function test_an_edit_of_a_row_deleted_here_is_not_applied(): void
    {
        config(['sync.role' => 'hub']);
        $this->apply([$this->line(1, 7, [], '2026-11-28 10:00:00.000000')], 'factory');
        Doctor::findOrFail(7)->delete();

        $this->apply([$this->line(2, 7, ['phone_no' => 'x'], '2026-11-28 10:10:00.000000', ['phone_no'])], 'factory');

        $this->assertDatabaseMissing('doctors', ['id' => 7]);
        $this->assertStringContainsString('the delete wins', $this->syncLogs()[0]);
    }

    public function test_a_delete_from_the_other_side_wins_over_an_edit_here(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        $this->apply([$this->line(1, 7, [], '2026-11-28 10:00:00.000000')], 'hub');
        Doctor::findOrFail(7)->update(['phone_no' => 'edited here']);

        $this->apply([['id' => 2, 'table_name' => 'doctors', 'record_id' => 7, 'operation' => 'delete', 'payload' => null,
            'changed_at' => '2026-11-28 09:59:00.000000', 'group_id' => null]], 'hub');

        $this->assertDatabaseMissing('doctors', ['id' => 7]);
        $this->assertTrue(SyncRowTimes::isDeleted('doctors', 7));
    }

    // ---- counters ----------------------------------------------------------------------

    public function test_cold_unit_kg_changes_from_both_sides_add_up(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        Schema::disableForeignKeyConstraints();
        DB::table('storage_units')->insert(['id' => 4, 'unit_code' => 'CH-0001', 'name' => 'Chiller 1', 'type' => 'Chiller',
            'capacity_kg' => 10000, 'occupied_kg' => 5000]);
        Schema::enableForeignKeyConstraints();
        Sanctum::actingAs(User::factory()->create());

        // factory: +800 through the app
        $this->postJson('/api/storage-units/4/adjust', ['delta_kg' => 800])->assertOk();
        $line = SyncOutboxLine::where('table_name', 'storage_units')->orderByDesc('id')->first();
        $this->assertSame('delta', $line->operation);
        $this->assertEquals(['column' => 'occupied_kg', 'delta' => 800], json_decode($line->payload, true));

        // web: -200 arrives as a delta
        $this->apply([['id' => 9, 'table_name' => 'storage_units', 'record_id' => 4, 'operation' => 'delta',
            'payload' => ['column' => 'occupied_kg', 'delta' => -200], 'changed_at' => '2026-11-28 10:00:00.000000', 'group_id' => null]], 'hub');

        $this->assertEquals(5600, DB::table('storage_units')->where('id', 4)->value('occupied_kg'));
    }

    public function test_a_delta_never_goes_below_zero_and_only_on_counter_fields(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        DB::table('storage_units')->insert(['id' => 4, 'unit_code' => 'CH-0001', 'name' => 'C', 'type' => 'Chiller',
            'capacity_kg' => 100, 'occupied_kg' => 50]); // sync: recorded (test)
        $this->apply([['id' => 1, 'table_name' => 'storage_units', 'record_id' => 4, 'operation' => 'delta',
            'payload' => ['column' => 'occupied_kg', 'delta' => -80], 'changed_at' => null, 'group_id' => null]], 'hub');
        $this->assertEquals(0, DB::table('storage_units')->where('id', 4)->value('occupied_kg'));

        [, $bad] = SyncApplier::check([['id' => 2, 'table_name' => 'storage_units', 'record_id' => 4, 'operation' => 'delta',
            'payload' => ['column' => 'capacity_kg', 'delta' => 5]]]);
        $this->assertSame('Delta on a field that is not a counter', $bad[1]);
    }

    // ---- saves stay whole --------------------------------------------------------------

    public function test_lines_of_one_save_apply_together_or_are_parked_together(): void
    {
        config(['sync.role' => 'hub']);
        $bad = $this->line(2, 8, ['column_only_elsewhere' => 'x'], '2026-11-28 10:00:00.000000', null, 'g-1');

        $parked = $this->apply([
            $this->line(1, 7, [], '2026-11-28 10:00:00.000000', null, 'g-1'),
            $bad,
            $this->line(3, 9, [], '2026-11-28 10:00:00.000000', null, 'g-2'),
        ], 'factory');

        $this->assertSame(1, $parked);
        $this->assertSame([9], DB::table('doctors')->pluck('id')->map(fn ($v) => (int) $v)->all());
        $conflict = DB::table('sync_conflicts')->first();
        $this->assertSame('g-1', $conflict->group_id);
        $this->assertCount(2, json_decode($conflict->lines, true));
        $this->assertStringContainsString('and 1 more change(s) of the same save', $this->syncLogs()[0]);
    }

    public function test_one_request_writes_one_group(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        Schema::disableForeignKeyConstraints();
        DB::table('storage_units')->insert([
            ['id' => 4, 'unit_code' => 'CH-0001', 'name' => 'Chiller 1', 'type' => 'Chiller', 'capacity_kg' => 9000, 'occupied_kg' => 1000],
            ['id' => 5, 'unit_code' => 'CH-0002', 'name' => 'Chiller 2', 'type' => 'Chiller', 'capacity_kg' => 9000, 'occupied_kg' => 0],
        ]);
        Schema::enableForeignKeyConstraints();
        Sanctum::actingAs(User::factory()->create());
        DB::table('sync_outbox')->delete(); // sync: recorded (test)

        $this->postJson('/api/storage-units/adjust-batch', ['changes' => [
            ['type' => 'Chiller', 'name' => 'Chiller 1', 'delta_kg' => -300],
            ['type' => 'Chiller', 'name' => 'Chiller 2', 'delta_kg' => 300],
        ]])->assertOk();

        $groups = SyncOutboxLine::pluck('group_id')->unique()->values()->all();
        $this->assertCount(1, $groups);
        $this->assertNotNull($groups[0]);
        $this->assertSame(2, SyncOutboxLine::count());
    }

    public function test_a_batch_never_splits_one_save(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory', 'sync.batch_lines' => 2]);
        SyncGroup::begin();
        $group = SyncGroup::current();
        foreach (['A', 'B', 'C'] as $n) {
            Doctor::create(['doctor_code' => "DOC-{$n}", 'name' => "Dr {$n}"]);
        }
        SyncGroup::end();
        Doctor::create(['doctor_code' => 'DOC-D', 'name' => 'Dr D']);

        $first = SyncBatch::take(SyncOutboxLine::whereNull('sent_at'));
        $this->assertCount(3, $first['lines']); // the save of three goes whole, over the limit of 2
        $this->assertSame([$group], array_values(array_unique(array_column($first['lines'], 'group_id'))));
        $this->assertTrue($first['more']);

        config(['sync.batch_bytes' => 1]); // byte limit hit inside a save → the save waits for the next batch
        $tiny = SyncBatch::take(SyncOutboxLine::whereNull('sent_at'));
        $this->assertCount(3, $tiny['lines']);
    }

    // ---- ids stay apart ---------------------------------------------------------------

    public function test_factory_rows_keep_factory_ids_after_web_rows_arrive(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        $first = Doctor::create(['doctor_code' => 'DOC-0001', 'name' => 'Dr Floor']);
        // a web doctor arrives with an online id — MySQL moves the table counter past it
        $this->apply([$this->line(1, 1_000_000_019, [], '2026-11-28 10:00:00.000000')], 'hub');

        $next = Doctor::create(['doctor_code' => 'DOC-0002', 'name' => 'Dr Floor 2']);

        $this->assertSame($first->id + 1, $next->id);
        $this->assertLessThan(1_000_000_000, $next->id);
    }

    public function test_hub_rows_keep_online_ids_after_factory_rows_arrive(): void
    {
        config(['sync.id_offset' => 1, 'sync.role' => 'hub']); // the real counter move is checked in IdOffsetTest
        $this->apply([$this->line(1, 7, [], '2026-11-28 10:00:00.000000')], 'factory');

        $web = Doctor::create(['doctor_code' => 'DOC-0031', 'name' => 'Dr Web']);

        $this->assertNotSame(7, $web->id);
    }

    // ---- rules, conflicts, clocks ------------------------------------------------------

    public function test_a_carton_in_two_dispatches_is_reported(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        Schema::disableForeignKeyConstraints();
        DB::table('cartons')->insert(['id' => 3, 'carton_number' => 'CTN-0142', 'barcode' => 'B-1', 'lot_id' => 1, 'status' => 'Dispatched',
            'number_of_packets' => 1, 'carton_weight_kg' => 20, 'packaging_material' => 'Box']);
        DB::table('dispatches')->insert(['id' => 1] + $this->dispatch('DSP-0031'));
        Schema::enableForeignKeyConstraints();

        $line = ['id' => 5, 'table_name' => 'dispatches', 'record_id' => 1_000_000_001, 'operation' => 'upsert',
            'payload' => ['id' => 1_000_000_001] + $this->dispatch('DSP-0051'),
            'changed_columns' => null, 'changed_at' => '2026-11-28 10:00:00.000000', 'group_id' => null];
        Schema::disableForeignKeyConstraints();
        $this->apply([$line], 'hub');
        Schema::enableForeignKeyConstraints();

        $this->assertDatabaseCount('dispatches', 2); // both kept
        $this->assertStringContainsString('Carton CTN-0142 is in 2 dispatches (DSP-0031, DSP-0051)', $this->syncLogs()[0]);
    }

    public function test_a_parked_conflict_can_be_retried_and_resolved(): void
    {
        config(['sync.role' => 'hub']);
        $this->apply([$this->line(1, 7, ['column_only_elsewhere' => 'x'], '2026-11-28 10:00:00.000000')], 'factory');
        $id = (int) DB::table('sync_conflicts')->value('id');

        $this->artisan('sync:conflicts')->expectsOutputToContain('doctors #7')->assertSuccessful();
        $this->artisan("sync:conflicts --retry={$id}")->assertFailed(); // still bad

        $this->artisan("sync:conflicts --resolve={$id}")->assertSuccessful();
        $this->artisan('sync:conflicts')->expectsOutput('No open sync conflicts.')->assertSuccessful();
    }

    public function test_status_warns_about_clocks_and_open_conflicts(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        Sanctum::actingAs(User::factory()->create());
        foreach (\App\Support\NumberSeries::keys() as $series) {
            \App\Support\Numbering::addReserve($series, 1, 10_000); // reserve full
        }

        SyncState::set('clock_skew_seconds', '-300');
        $this->getJson('/api/sync/status')->assertJsonPath('last_error',
            "This server's clock differs from the online server by 300 seconds — set the Windows time to update automatically.");

        SyncState::set('clock_skew_seconds', '5');
        DB::table('sync_conflicts')->insert(['origin' => 'hub', 'lines' => '[]', 'reason' => 'x']); // sync: recorded (test)
        $this->getJson('/api/sync/status')->assertJsonPath('last_error', '1 sync conflict(s) not applied — see Event Logs (module Sync)');
    }
}
