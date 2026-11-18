<?php

namespace Tests\Feature\Sync;

use App\Models\Doctor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OutboxRecordingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sync.role' => 'source']);
    }

    private function signIn(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    private function lines(?string $table = null)
    {
        return DB::table('sync_outbox')
            ->when($table, fn ($q) => $q->where('table_name', $table))
            ->orderBy('id')->get();
    }

    public function test_create_writes_upsert_line_with_db_row(): void
    {
        $this->signIn();
        $id = $this->postJson('/api/doctors', ['name' => 'Dr A'])->assertCreated()->json('id');

        $lines = $this->lines('doctors');
        $this->assertCount(1, $lines);
        $this->assertSame('upsert', $lines[0]->operation);
        $this->assertEquals($id, $lines[0]->record_id);
        $payload = json_decode($lines[0]->payload, true);
        $this->assertSame('DOC-0001', $payload['doctor_code']);
        $this->assertArrayHasKey('created_at', $payload);
        $this->assertNotNull($payload['created_at']);
    }

    public function test_update_and_delete_write_lines_in_order(): void
    {
        $this->signIn();
        $id = $this->postJson('/api/doctors', ['name' => 'Dr A'])->json('id');
        $this->putJson("/api/doctors/{$id}", ['name' => 'Dr B'])->assertOk();
        $this->deleteJson("/api/doctors/{$id}")->assertSuccessful();

        $lines = $this->lines('doctors');
        $this->assertSame(['upsert', 'upsert', 'delete'], $lines->pluck('operation')->all());
        $this->assertSame('Dr B', json_decode($lines[1]->payload, true)['name']);
        $this->assertNull($lines[2]->payload);
    }

    public function test_role_off_writes_nothing(): void
    {
        config(['sync.role' => 'off']);
        $this->signIn();
        $this->postJson('/api/doctors', ['name' => 'Dr A'])->assertCreated();

        $this->assertCount(0, $this->lines());
    }

    public function test_never_synced_tables_skipped(): void
    {
        User::factory()->create(['email' => 'op@example.test', 'password' => 'pw-test-123']);
        $this->postJson('/api/login', ['email' => 'op@example.test', 'password' => 'pw-test-123'])->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertCount(0, $this->lines('personal_access_tokens'));
    }

    public function test_user_line_has_hash_not_plain_password(): void
    {
        User::factory()->create(['email' => 'u1@example.test', 'password' => 'secret-test-1']);

        $line = $this->lines('users')->first();
        $this->assertNotNull($line);
        $this->assertStringStartsWith('$2y$', json_decode($line->payload, true)['password']);
        $this->assertSame(0, DB::table('sync_outbox')->where('payload', 'like', '%secret-test-1%')->count());
    }

    public function test_rolled_back_save_leaves_no_line(): void
    {
        try {
            DB::transaction(function () {
                Doctor::create(['name' => 'Dr X', 'doctor_code' => 'DOC-0099']);
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }

        $this->assertDatabaseCount('doctors', 0);
        $this->assertCount(0, $this->lines());
    }

    public function test_deliberate_4xx_after_a_write_keeps_the_write_like_today(): void
    {
        // e.g. camera checksum mismatch: the Reject event log is written, then 422 is returned
        $this->signIn();
        $this->postJson('/api/capture-evidence', [
            'uuid' => '33333333-3333-4333-8333-333333333333', 'slaughter_id' => 'SL-1', 'capture_set_id' => 'set-1',
            'captured_at' => '2026-11-18 10:00:00', 'source' => 'usb', 'mode' => 'manual',
            'sha256' => str_repeat('0', 64), 'image' => base64_encode('not-the-hash'),
        ])->assertStatus(422);

        $this->assertDatabaseHas('event_logs', ['action' => 'Reject', 'screen' => 'Camera Evidence']);
        $this->assertCount(1, $this->lines('event_logs'));
    }

    public function test_request_that_errors_after_saving_leaves_no_line(): void
    {
        Route::middleware('api')->post('/api/_sync-test-fail', function () {
            Doctor::create(['name' => 'Dr Y', 'doctor_code' => 'DOC-0098']);
            abort(500, 'fail after save');
        });

        $this->postJson('/api/_sync-test-fail')->assertStatus(500);

        $this->assertDatabaseCount('doctors', 0);
        $this->assertCount(0, $this->lines());
    }

    public function test_noop_update_writes_no_line(): void
    {
        $doctor = Doctor::create(['name' => 'Dr A', 'doctor_code' => 'DOC-0001']);
        $count = $this->lines()->count();

        $doctor->update(['name' => 'Dr A']);

        $this->assertSame($count, $this->lines()->count());
    }
}
