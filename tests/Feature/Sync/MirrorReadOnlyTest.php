<?php

namespace Tests\Feature\Sync;

use App\Models\Doctor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MirrorReadOnlyTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'Online is view-only. Please enter data on the factory Local Server.';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        // Rows a mirror would have received from the Local Server.
        $this->user = User::factory()->create(['email' => 'op@example.test', 'password' => 'pw-test-123']);
        config(['sync.role' => 'mirror']);
    }

    private function signIn(): void
    {
        Sanctum::actingAs($this->user);
    }

    public function test_get_allowed(): void
    {
        $this->signIn();
        $this->getJson('/api/doctors')->assertOk();
    }

    public function test_post_put_delete_blocked_with_message(): void
    {
        config(['sync.role' => 'off']);
        $doctor = Doctor::create(['name' => 'Dr A', 'doctor_code' => 'DOC-0001']);
        config(['sync.role' => 'mirror']);
        $this->signIn();

        $this->postJson('/api/doctors', ['name' => 'Dr B'])->assertStatus(403)->assertExactJson(['message' => self::MESSAGE]);
        $this->putJson("/api/doctors/{$doctor->id}", ['name' => 'Dr C'])->assertStatus(403)->assertExactJson(['message' => self::MESSAGE]);
        $this->deleteJson("/api/doctors/{$doctor->id}")->assertStatus(403)->assertExactJson(['message' => self::MESSAGE]);
        $this->assertSame(['Dr A'], DB::table('doctors')->pluck('name')->all());
    }

    public function test_login_and_logout_allowed(): void
    {
        $token = $this->postJson('/api/login', ['email' => 'op@example.test', 'password' => 'pw-test-123'])
            ->assertOk()->json('token');
        $this->app['session']->flush(); // next request is a fresh one carrying only the token
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->postJson('/api/logout')->assertNoContent();
    }

    public function test_login_does_not_touch_users_row(): void
    {
        $before = (array) DB::table('users')->where('id', $this->user->id)->first();
        $this->travel(5)->minutes();

        $this->postJson('/api/login', ['email' => 'op@example.test', 'password' => 'pw-test-123'])->assertOk();

        $this->assertEquals($before, (array) DB::table('users')->where('id', $this->user->id)->first());
    }

    public function test_event_logs_post_returns_204_and_writes_nothing(): void
    {
        $this->signIn();
        $this->postJson('/api/event-logs', ['module' => 'Carcass Weight', 'screen' => 'Camera Error', 'action' => 'Reject'])
            ->assertNoContent();
        $this->assertDatabaseCount('event_logs', 0);
    }

    public function test_evidence_view_writes_no_event_log(): void
    {
        Storage::fake('evidence');
        Storage::disk('evidence')->put('2026/11/a.jpg', 'jpeg');
        DB::table('capture_evidence')->insert([
            'uuid' => '11111111-1111-1111-1111-111111111111', 'slaughter_id' => 'SL-1', 'capture_set_id' => 'set-1',
            'captured_at' => now(), 'source' => 'usb', 'mode' => 'manual', 'file_path' => '2026/11/a.jpg',
            'file_size' => 4, 'mime' => 'image/jpeg', 'sha256' => hash('sha256', 'jpeg'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->signIn();

        $this->get('/api/capture-evidence/11111111-1111-1111-1111-111111111111/file')->assertOk();
        $this->get('/api/capture-evidence/11111111-1111-1111-1111-111111111111/file?download=1')->assertOk();
        $this->assertDatabaseCount('event_logs', 0);
    }

    public function test_change_password_blocked(): void
    {
        $this->signIn();
        $this->postJson('/api/change-password', ['current_password' => 'pw-test-123', 'password' => 'new-pw-test-1', 'password_confirmation' => 'new-pw-test-1'])
            ->assertStatus(403);
    }

    public function test_model_save_on_mirror_never_writes_a_synced_table(): void
    {
        // Safety net for code paths that save during a GET (e.g. firstOrCreate).
        $saved = (new Doctor(['name' => 'Dr Z', 'doctor_code' => 'DOC-0009']))->save();

        $this->assertFalse($saved);
        $this->assertDatabaseCount('doctors', 0);
    }

    public function test_role_off_allows_writes(): void
    {
        config(['sync.role' => 'off']);
        $this->signIn();
        $this->postJson('/api/doctors', ['name' => 'Dr B'])->assertCreated();
    }
}
