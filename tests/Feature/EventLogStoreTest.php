<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EventLogStoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create());
    }

    public function test_entry_without_screen_is_saved_with_module_as_screen(): void
    {
        $this->postJson('/api/event-logs', ['module' => 'doctors', 'action' => 'Update'])->assertCreated();

        $this->assertDatabaseHas('event_logs', ['module' => 'doctors', 'screen' => 'doctors', 'action' => 'Update']);
    }

    public function test_entry_without_module_or_action_is_saved_with_defaults(): void
    {
        $this->postJson('/api/event-logs', ['new_value' => 'x'])->assertCreated();

        $this->assertDatabaseHas('event_logs', ['module' => 'General', 'screen' => 'General', 'action' => 'Update']);
    }
}
