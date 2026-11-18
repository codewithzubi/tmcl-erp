<?php

namespace Tests\Feature\Sync;

use App\Models\SyncOutboxLine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StatusTest extends TestCase
{
    use RefreshDatabase;

    private function line(array $extra = []): SyncOutboxLine
    {
        return SyncOutboxLine::create($extra + [
            'table_name' => 'doctors', 'record_id' => 1, 'operation' => 'upsert', 'payload' => '{}',
            'has_file' => false, 'attempts' => 0, 'created_at' => now(),
        ]);
    }

    public function test_counts_and_fields(): void
    {
        Sanctum::actingAs(User::factory()->create()); // before role source, so no users line
        config(['sync.role' => 'source']);
        $this->line(['sent_at' => '2026-11-18 10:00:00']);
        $this->line(['sent_at' => '2026-11-18 10:41:00']);
        $this->line(['created_at' => '2026-11-18 10:42:00', 'attempts' => 2, 'last_error' => '500: Server Error']);
        $this->line(['created_at' => '2026-11-18 10:43:00']);
        $this->line(['created_at' => '2026-11-18 10:44:00']);

        $this->getJson('/api/sync/status')->assertOk()->assertJson([
            'role' => 'source',
            'pending' => 3,
            'last_error' => '500: Server Error',
        ])->assertJsonPath('last_success_at', fn ($v) => str_starts_with((string) $v, '2026-11-18T10:41:00'))
            ->assertJsonPath('oldest_pending_at', fn ($v) => str_starts_with((string) $v, '2026-11-18T10:42:00'));
    }

    public function test_recent_error_on_sent_line_shown_when_first_unsent_is_clean(): void
    {
        Sanctum::actingAs(User::factory()->create());
        config(['sync.role' => 'source']);
        $this->line(['sent_at' => now(), 'last_error' => 'File missing on Local Server: a.jpg']);

        $this->getJson('/api/sync/status')->assertJson(['pending' => 0, 'last_error' => 'File missing on Local Server: a.jpg']);
    }

    public function test_role_echoes_config(): void
    {
        config(['sync.role' => 'off']);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/sync/status')->assertOk()->assertJson(['role' => 'off', 'pending' => 0, 'last_success_at' => null, 'last_error' => null]);
    }

    public function test_unauthenticated_401(): void
    {
        $this->getJson('/api/sync/status')->assertStatus(401);
    }
}
