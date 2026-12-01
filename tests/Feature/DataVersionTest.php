<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\DataVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DataVersionTest extends TestCase
{
    use RefreshDatabase;

    private function version(): string
    {
        return $this->getJson('/api/data-version')->assertOk()->json('version');
    }

    public function test_needs_login(): void
    {
        $this->getJson('/api/data-version')->assertUnauthorized();
    }

    public function test_changes_after_a_save_only(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $v1 = $this->version();
        $this->getJson('/api/doctors')->assertOk();
        $this->assertSame($v1, $this->version(), 'a read must not change it');

        $this->postJson('/api/doctors', ['name' => 'Dr Ali'])->assertCreated();
        $v2 = $this->version();
        $this->assertNotSame($v1, $v2);

        $this->postJson('/api/doctors', ['name' => ''])->assertStatus(422);
        $this->assertSame($v2, $this->version(), 'a refused save must not change it');

        $this->postJson('/api/event-logs', ['action' => 'View', 'description' => 'x'])->assertSuccessful();
        $this->assertSame($v2, $this->version(), 'event logs are ignored');
    }

    public function test_announced_after_commit(): void
    {
        // The middleware is the outermost api middleware.
        $group = Route::getMiddlewareGroups()['api'];
        $this->assertSame(\App\Http\Middleware\BumpDataVersion::class, $group[0]);
    }

    public function test_bump_gives_new_value(): void
    {
        $a = DataVersion::current();
        DataVersion::bump();
        $this->assertNotSame($a, DataVersion::current());
    }
}
