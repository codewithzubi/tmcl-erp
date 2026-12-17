<?php

namespace Tests\Feature\Sync;

use App\Models\CarcassWeightRecord;
use App\Models\Doctor;
use App\Models\User;
use App\Support\Sync\SchemaVersion;
use App\Support\Sync\SyncState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/** Two-way sync: online "hub" takes web entries, factory pulls them. */
class TwoWayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // ALTER TABLE (sync:hub-setup) would end the test transaction, so the
        // tests use a low offset; IdOffsetTest checks the real one.
        config(['sync.key' => 'test-key', 'sync.id_offset' => 1, 'sync.target_url' => 'https://hub.test/api']);
    }

    private function doctorLine(int $lineId, int $id, string $name): array
    {
        return [
            'id' => $lineId, 'table_name' => 'doctors', 'record_id' => $id, 'operation' => 'upsert',
            'payload' => ['id' => $id, 'doctor_code' => 'DOC-'.str_pad((string) $id, 4, '0', STR_PAD_LEFT), 'name' => $name,
                'created_at' => '2026-11-28 10:00:00', 'updated_at' => '2026-11-28 10:00:00'],
        ];
    }

    private function carcass(int $id): void
    {
        Schema::disableForeignKeyConstraints();
        DB::table('slaughter_records')->insert(['id' => 5, 'animal_code' => 'SL-5', 'animal_sequence_number' => 5,
            'slaughter_date' => '2026-11-28', 'slaughter_operator' => 'op']);
        DB::table('carcass_weight_records')->insert(['id' => $id, 'slaughter_record_id' => 5, 'hanging_weight' => 100,
            'weight_date_time' => '2026-11-28 10:00:00', 'scale_id' => 's', 'left_hind_quarter' => 25,
            'right_hind_quarter' => 25, 'left_fore_quarter' => 25, 'right_fore_quarter' => 25, 'final_carcass_weight' => 100]);
        Schema::enableForeignKeyConstraints();
    }

    // ---- hub: web writes are recorded, factory lines are not echoed ---------

    public function test_hub_records_web_writes_in_its_outbox(): void
    {
        config(['sync.role' => 'hub']);
        Sanctum::actingAs(User::factory()->create());
        DB::table('sync_outbox')->delete(); // sync: recorded (test)

        $this->postJson('/api/doctors', ['name' => 'Dr Web'])->assertCreated();

        $this->assertDatabaseHas('sync_outbox', ['table_name' => 'doctors', 'operation' => 'upsert']);
    }

    public function test_hub_applies_factory_lines_without_echoing_them_back(): void
    {
        config(['sync.role' => 'hub']);

        $this->postJson('/api/sync/receive', [
            'schema_version' => SchemaVersion::current(),
            'lines' => [$this->doctorLine(1, 7, 'Dr Factory')],
        ], ['X-Sync-Key' => 'test-key'])->assertOk();

        $this->assertSame('Dr Factory', DB::table('doctors')->where('id', 7)->value('name'));
        $this->assertDatabaseCount('sync_outbox', 0);
    }

    public function test_hub_refuses_a_web_row_in_the_factory_id_range(): void
    {
        Sanctum::actingAs(User::factory()->create()); // before the hub role (its id is low)
        config(['sync.role' => 'hub', 'sync.id_offset' => 1_000_000_000]);

        $this->postJson('/api/doctors', ['name' => 'Dr Web'])->assertStatus(500);

        $this->assertDatabaseCount('doctors', 0); // rolled back
        $this->assertDatabaseCount('sync_outbox', 0);
    }

    // ---- hub: weighing and photos stay on the desktop -----------------------

    public function test_hub_blocks_new_weighing_and_weight_changes_but_allows_approval(): void
    {
        $this->carcass(3);
        config(['sync.role' => 'hub']);
        $record = CarcassWeightRecord::findOrFail(3);

        $record->update(['supervisor_approval' => 'Approved']);
        $this->assertSame('Approved', $record->fresh()->supervisor_approval);

        try {
            $record->update(['left_hind_quarter' => 30]);
            $this->fail('weight change must be refused on the hub');
        } catch (AccessDeniedHttpException) {
            $this->assertEquals(25, $record->fresh()->left_hind_quarter);
        }

        $this->expectException(AccessDeniedHttpException::class);
        CarcassWeightRecord::create(['slaughter_record_id' => 5, 'hanging_weight' => 1, 'weight_date_time' => now(),
            'scale_id' => 's', 'left_hind_quarter' => 0, 'right_hind_quarter' => 0, 'left_fore_quarter' => 0,
            'right_fore_quarter' => 0, 'final_carcass_weight' => 0]);
    }

    public function test_weight_changes_stay_allowed_on_the_factory(): void
    {
        $this->carcass(3);
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);

        CarcassWeightRecord::findOrFail(3)->update(['left_hind_quarter' => 30]);

        $this->assertEquals(30, CarcassWeightRecord::findOrFail(3)->left_hind_quarter);
    }

    // Dec 2026 — deleting an animal only hides it (deleted_at). That must
    // reach the other server as an ordinary change of the row, never as a
    // real delete, so both keep it and both hide it.
    public function test_deleted_animal_travels_as_a_hidden_row_not_a_delete(): void
    {
        $this->carcass(3);
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        User::factory()->create(['email' => 'boss@test.local', 'password' => \Illuminate\Support\Facades\Hash::make('pw-boss')]);
        Sanctum::actingAs(User::factory()->create());
        DB::table('sync_outbox')->delete(); // sync: recorded (test)

        $this->deleteJson('/api/carcass-weight-records/3', ['reason' => 'weighed twice',
            'authorizer_email' => 'boss@test.local', 'authorizer_password' => 'pw-boss'])->assertNoContent();

        $lines = DB::table('sync_outbox')->where('table_name', 'carcass_weight_records')->get();
        $this->assertCount(1, $lines);
        $this->assertSame('upsert', $lines[0]->operation);
        $this->assertContains('deleted_at', json_decode($lines[0]->changed_columns, true));
        $payload = json_decode($lines[0]->payload, true);
        $this->assertNotNull($payload['deleted_at']);

        // The hub receives that line: the row stays, hidden.
        DB::table('carcass_weight_records')->where('id', 3)->update(['deleted_at' => null, 'delete_reason' => null]); // sync: recorded (test)
        config(['sync.role' => 'hub']);
        $line = ['id' => 1, 'table_name' => 'carcass_weight_records', 'record_id' => 3, 'operation' => 'upsert',
            'payload' => $payload, 'changed_columns' => json_decode($lines[0]->changed_columns, true), 'changed_at' => $lines[0]->changed_at];
        $this->postJson('/api/sync/receive', ['schema_version' => SchemaVersion::current(), 'lines' => [$line]], ['X-Sync-Key' => 'test-key'])->assertOk();

        $this->assertNotNull(DB::table('carcass_weight_records')->where('id', 3)->value('deleted_at'));
        // Its version comes along as it is (not one more on this side).
        $this->assertSame($payload['version'], (int) DB::table('carcass_weight_records')->where('id', 3)->value('version'));
        $this->assertNull(CarcassWeightRecord::find(3));
    }

    // ---- hub: /sync/pull ----------------------------------------------------

    public function test_pull_endpoint_gives_lines_after_the_cursor_and_marks_earlier_ones_sent(): void
    {
        config(['sync.role' => 'hub']);
        foreach (['Dr A', 'Dr B', 'Dr C'] as $name) {
            Doctor::create(['doctor_code' => 'DOC-'.$name, 'name' => $name]);
        }
        $ids = DB::table('sync_outbox')->orderBy('id')->pluck('id')->all();
        $body = fn (int $after) => ['schema_version' => SchemaVersion::current(), 'after' => $after];

        $this->postJson('/api/sync/pull', $body(0), ['X-Sync-Key' => 'test-key'])
            ->assertOk()->assertJsonCount(3, 'lines')->assertJsonPath('more', false)
            ->assertJsonPath('lines.0.table_name', 'doctors');

        $this->postJson('/api/sync/pull', $body($ids[1]), ['X-Sync-Key' => 'test-key'])
            ->assertOk()->assertJsonCount(1, 'lines')->assertJsonPath('lines.0.id', $ids[2]);
        $this->assertSame(2, DB::table('sync_outbox')->whereNotNull('sent_at')->count());

        $this->postJson('/api/sync/pull', $body(0), ['X-Sync-Key' => 'wrong'])->assertStatus(401);
        $this->postJson('/api/sync/pull', ['schema_version' => 'old', 'after' => 0], ['X-Sync-Key' => 'test-key'])->assertStatus(409);

        config(['sync.role' => 'mirror']);
        $this->postJson('/api/sync/pull', $body(0), ['X-Sync-Key' => 'test-key'])->assertStatus(403); // mirror is view-only
        config(['sync.role' => 'source']);
        $this->postJson('/api/sync/pull', $body(0), ['X-Sync-Key' => 'test-key'])->assertNotFound();
    }

    // ---- factory: sync:pull -------------------------------------------------

    public function test_factory_pull_applies_lines_once_and_moves_the_cursor(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        $calls = [];
        Http::fake(['hub.test/*' => function ($request) use (&$calls) {
            $calls[] = $request['after'];

            return Http::response(['lines' => $request['after'] < 11
                ? [$this->doctorLine(10, 1_000_000_001, 'Dr Web'), $this->doctorLine(11, 1_000_000_002, 'Dr Web 2')]
                : [], 'more' => false]);
        }]);

        $this->artisan('sync:pull')->assertSuccessful();

        $this->assertSame(['0'], array_map('strval', $calls));
        $this->assertSame('11', SyncState::get('pull_cursor'));
        $this->assertSame('Dr Web', DB::table('doctors')->where('id', 1_000_000_001)->value('name'));
        $this->assertDatabaseCount('sync_outbox', 0); // not sent back to online
        $this->assertNull(SyncState::get('pull_last_error'));

        $this->artisan('sync:pull')->assertSuccessful(); // asks after 11, gets nothing new
        $this->assertSame(11, (int) end($calls));
        $this->assertDatabaseCount('doctors', 2);
    }

    public function test_factory_pull_keeps_asking_while_the_hub_has_more(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        Http::fake(['hub.test/*' => fn ($request) => Http::response(match ((int) $request['after']) {
            0 => ['lines' => [$this->doctorLine(1, 1_000_000_001, 'A')], 'more' => true],
            1 => ['lines' => [$this->doctorLine(2, 1_000_000_002, 'B')], 'more' => false],
            default => ['lines' => [], 'more' => false],
        })]);

        $this->artisan('sync:pull')->assertSuccessful();

        Http::assertSentCount(2);
        $this->assertDatabaseCount('doctors', 2);
        $this->assertSame('2', SyncState::get('pull_cursor'));
    }

    public function test_factory_pull_stops_on_a_bad_line_and_keeps_the_cursor(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        Http::fake(['hub.test/*' => Http::response(['lines' => [
            $this->doctorLine(1, 1_000_000_001, 'A'),
            ['id' => 2, 'table_name' => 'sessions', 'record_id' => 1, 'operation' => 'upsert', 'payload' => ['id' => 1]],
        ], 'more' => false])]);

        $this->artisan('sync:pull')->assertSuccessful();

        $this->assertDatabaseCount('doctors', 0);
        $this->assertNull(SyncState::get('pull_cursor'));
        $this->assertStringContainsString('Table not allowed: sessions', (string) SyncState::get('pull_last_error'));
    }

    public function test_factory_pull_records_an_unreachable_hub(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        Http::fake(['hub.test/*' => Http::response(['message' => 'Server busy'], 503)]);

        $this->artisan('sync:pull')->assertSuccessful();

        $this->assertSame('503: Server busy', SyncState::get('pull_last_error'));
    }

    public function test_factory_still_pushes_its_own_changes(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        Doctor::create(['doctor_code' => 'DOC-0001', 'name' => 'Dr Floor']);
        Http::fake(['hub.test/*' => fn ($request) => Http::response(['applied_through' => max(array_column($request['lines'], 'id'))])]);

        $this->artisan('sync:push')->assertSuccessful();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sync/receive'));
        $this->assertSame(0, DB::table('sync_outbox')->whereNull('sent_at')->count());
    }

    public function test_status_on_the_factory_keeps_the_desktop_box_and_shows_pull_errors(): void
    {
        config(['sync.id_offset' => 1_000_000_000, 'sync.role' => 'factory']);
        Sanctum::actingAs(User::factory()->create());
        SyncState::set('pull_last_error', '503: Server busy');

        $this->getJson('/api/sync/status')
            ->assertOk()
            ->assertJsonPath('role', 'source')
            ->assertJsonPath('mode', 'factory')
            ->assertJsonPath('last_error', 'From online: 503: Server busy');
    }
}
