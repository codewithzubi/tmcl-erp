<?php

namespace Tests\Feature\Sync;

use App\Support\Sync\SchemaVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReceiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sync.role' => 'mirror', 'sync.key' => 'test-key']);
    }

    private function doctor(int $id, string $name): array
    {
        return [
            'id' => $id, 'table_name' => 'doctors', 'record_id' => $id, 'operation' => 'upsert',
            'payload' => ['id' => $id, 'doctor_code' => 'DOC-'.str_pad((string) $id, 4, '0', STR_PAD_LEFT), 'name' => $name,
                'created_at' => '2026-11-18 10:00:00', 'updated_at' => '2026-11-18 10:00:00'],
        ];
    }

    private function send(array $lines, ?string $key = 'test-key', ?string $version = null)
    {
        return $this->postJson('/api/sync/receive', [
            'schema_version' => $version ?? SchemaVersion::current(),
            'lines' => $lines,
        ], $key === null ? [] : ['X-Sync-Key' => $key]);
    }

    public function test_upsert_inserts_with_same_id_then_updates(): void
    {
        $this->send([$this->doctor(7, 'Dr A')])->assertOk()->assertJson(['applied_through' => 7]);
        $this->assertSame('Dr A', DB::table('doctors')->where('id', 7)->value('name'));

        $line = $this->doctor(7, 'Dr B');
        $line['id'] = 8;
        $this->send([$line])->assertOk()->assertJson(['applied_through' => 8]);
        $this->assertSame('Dr B', DB::table('doctors')->where('id', 7)->value('name'));
        $this->assertDatabaseCount('doctors', 1);
    }

    public function test_same_batch_twice_is_idempotent(): void
    {
        $batch = [$this->doctor(1, 'Dr A'), $this->doctor(2, 'Dr B')];
        $this->send($batch)->assertOk()->assertJson(['applied_through' => 2]);
        $first = DB::table('doctors')->orderBy('id')->get();

        $this->send($batch)->assertOk()->assertJson(['applied_through' => 2]);
        $this->assertEquals($first, DB::table('doctors')->orderBy('id')->get());
    }

    public function test_delete_cascades_like_local(): void
    {
        Schema::disableForeignKeyConstraints();
        DB::table('slaughter_records')->insert(['id' => 5, 'animal_code' => 'SL-5', 'animal_sequence_number' => 5,
            'slaughter_date' => '2026-11-18', 'slaughter_operator' => 'op']);
        Schema::enableForeignKeyConstraints();
        $record = ['id' => 3, 'slaughter_record_id' => 5, 'hanging_weight' => 1, 'weight_date_time' => '2026-11-18 10:00:00',
            'scale_id' => 's', 'left_hind_quarter' => 0, 'right_hind_quarter' => 0, 'left_fore_quarter' => 0,
            'right_fore_quarter' => 0, 'final_carcass_weight' => 0];

        $this->send([
            ['id' => 1, 'table_name' => 'carcass_weight_records', 'record_id' => 3, 'operation' => 'upsert', 'payload' => $record],
        ])->assertOk();
        $this->assertDatabaseCount('carcass_weight_records', 1);

        $this->send([
            ['id' => 2, 'table_name' => 'slaughter_records', 'record_id' => 5, 'operation' => 'delete', 'payload' => null],
        ])->assertOk();
        $this->assertDatabaseCount('slaughter_records', 0);
        $this->assertDatabaseCount('carcass_weight_records', 0);
    }

    public function test_wrong_key_401(): void
    {
        $this->send([$this->doctor(1, 'Dr A')], 'nope')->assertStatus(401);
        $this->send([$this->doctor(1, 'Dr A')], null)->assertStatus(401);
        $this->assertDatabaseCount('doctors', 0);
    }

    public function test_empty_configured_key_rejects_everything(): void
    {
        config(['sync.key' => '']);
        $this->send([$this->doctor(1, 'Dr A')], '')->assertStatus(401);
    }

    public function test_role_off_404(): void
    {
        config(['sync.role' => 'off']);
        $this->send([$this->doctor(1, 'Dr A')])->assertStatus(404);
        config(['sync.role' => 'source']);
        $this->send([$this->doctor(1, 'Dr A')])->assertStatus(404);
    }

    public function test_schema_mismatch_409_applies_nothing(): void
    {
        $this->send([$this->doctor(1, 'Dr A')], 'test-key', '2099_01_01_000000_future')
            ->assertStatus(409)
            ->assertJson(['message' => 'The online server is on a different version — update the online server first']);
        $this->assertDatabaseCount('doctors', 0);
    }

    public function test_never_synced_table_422(): void
    {
        $this->send([['id' => 1, 'table_name' => 'personal_access_tokens', 'record_id' => 1, 'operation' => 'delete', 'payload' => null]])
            ->assertStatus(422)->assertJson(['line_id' => 1]);
    }

    public function test_unknown_table_422_applies_nothing(): void
    {
        $this->send([
            $this->doctor(1, 'Dr A'),
            ['id' => 2, 'table_name' => 'no_such_table', 'record_id' => 1, 'operation' => 'upsert', 'payload' => ['id' => 1]],
        ])->assertStatus(422)->assertJson(['line_id' => 2]);
        $this->assertDatabaseCount('doctors', 0);
    }

    public function test_a_save_the_database_refuses_is_parked_and_the_rest_applies(): void
    {
        $bad = $this->doctor(2, 'Dr B');
        $bad['payload']['column_only_on_local'] = 'x';
        $this->send([$this->doctor(1, 'Dr A'), $bad, $this->doctor(3, 'Dr C')])
            ->assertOk()->assertJson(['applied_through' => 3, 'parked' => 1]);

        $this->assertEqualsCanonicalizing([1, 3], DB::table('doctors')->pluck('id')->map(fn ($v) => (int) $v)->all());
        $conflict = DB::table('sync_conflicts')->first();
        $this->assertSame(2, json_decode($conflict->lines, true)[0]['id']);
        $this->assertStringContainsString('column_only_on_local', $conflict->reason);
    }

    public function test_evidence_file_written_when_checksum_matches(): void
    {
        Storage::fake('evidence');
        $bytes = 'jpeg-bytes';
        $line = $this->doctor(1, 'Dr A');
        $line['file'] = ['path' => '2026/11/a.jpg', 'base64' => base64_encode($bytes), 'sha256' => hash('sha256', $bytes)];

        $this->send([$line])->assertOk();
        Storage::disk('evidence')->assertExists('2026/11/a.jpg');
        $this->assertSame($bytes, Storage::disk('evidence')->get('2026/11/a.jpg'));
    }

    public function test_bad_checksum_422(): void
    {
        Storage::fake('evidence');
        $line = $this->doctor(1, 'Dr A');
        $line['file'] = ['path' => '2026/11/a.jpg', 'base64' => base64_encode('x'), 'sha256' => str_repeat('0', 64)];

        $this->send([$line])->assertStatus(422)->assertJson(['line_id' => 1]);
        Storage::disk('evidence')->assertMissing('2026/11/a.jpg');
        $this->assertDatabaseCount('doctors', 0);
    }

    public function test_file_path_outside_evidence_folder_422(): void
    {
        Storage::fake('evidence');
        $line = $this->doctor(1, 'Dr A');
        $line['file'] = ['path' => '../../.env', 'base64' => base64_encode('x'), 'sha256' => hash('sha256', 'x')];

        $this->send([$line])->assertStatus(422);
    }

    public function test_replayed_batch_after_lost_response_still_200(): void
    {
        // child upsert then parent delete in one batch; mirror applied it but the response was lost
        Schema::disableForeignKeyConstraints();
        DB::table('slaughter_records')->insert(['id' => 5, 'animal_code' => 'SL-5', 'animal_sequence_number' => 5,
            'slaughter_date' => '2026-11-18', 'slaughter_operator' => 'op']);
        Schema::enableForeignKeyConstraints();
        $batch = [
            ['id' => 10, 'table_name' => 'carcass_weight_records', 'record_id' => 3, 'operation' => 'upsert', 'payload' => [
                'id' => 3, 'slaughter_record_id' => 5, 'hanging_weight' => 1, 'weight_date_time' => '2026-11-18 10:00:00',
                'scale_id' => 's', 'left_hind_quarter' => 0, 'right_hind_quarter' => 0, 'left_fore_quarter' => 0,
                'right_fore_quarter' => 0, 'final_carcass_weight' => 0]],
            ['id' => 11, 'table_name' => 'slaughter_records', 'record_id' => 5, 'operation' => 'delete', 'payload' => null],
        ];

        $this->send($batch)->assertOk()->assertJson(['applied_through' => 11]);
        $this->send($batch)->assertOk()->assertJson(['applied_through' => 11]);

        $this->assertDatabaseCount('slaughter_records', 0);
        $this->assertDatabaseCount('carcass_weight_records', 0);
    }

    public function test_strings_arrive_exactly_as_sent(): void
    {
        $line = $this->doctor(1, 'Dr A  ');
        $line['payload']['phone_no'] = '';

        $this->send([$line])->assertOk();

        $row = DB::table('doctors')->where('id', 1)->first();
        $this->assertSame('Dr A  ', $row->name);
        $this->assertSame('', $row->phone_no);
    }

    public function test_error_message_does_not_carry_row_values(): void
    {
        $line = ['id' => 1, 'table_name' => 'users', 'record_id' => 9, 'operation' => 'upsert', 'payload' => [
            'id' => 9, 'name' => 'U', 'email' => 'u@example.test', 'password' => '$2y$04$secrethashvalue', 'column_only_on_local' => 1]];

        $this->send([$line])->assertOk()->assertJson(['parked' => 1]);

        $reason = DB::table('sync_conflicts')->value('reason');
        $this->assertStringNotContainsString('secrethashvalue', $reason);
        $this->assertStringNotContainsString('u@example.test', $reason);
    }
}
