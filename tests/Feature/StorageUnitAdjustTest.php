<?php

namespace Tests\Feature;

use App\Models\StorageUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StorageUnitAdjustTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create());
    }

    private function unit(string $name, float $occupied = 0, string $type = 'Chiller'): StorageUnit
    {
        return StorageUnit::create([
            'unit_code' => strtoupper(substr($type, 0, 2)).'-'.$name,
            'name' => $name,
            'type' => $type,
            'capacity_kg' => 5000,
            'occupied_kg' => $occupied,
        ]);
    }

    public function test_adjust_adds_and_clamps_at_zero(): void
    {
        $u = $this->unit('A', 100);

        $this->postJson("/api/storage-units/{$u->id}/adjust", ['delta_kg' => 50])->assertOk();
        $this->assertEquals(150, (float) $u->fresh()->occupied_kg);

        $this->postJson("/api/storage-units/{$u->id}/adjust", ['delta_kg' => -500])->assertOk();
        $this->assertEquals(0, (float) $u->fresh()->occupied_kg);
    }

    public function test_batch_applies_all_changes(): void
    {
        $a = $this->unit('Chiller A', 0);
        $b = $this->unit('Chiller B', 300);

        $this->postJson('/api/storage-units/adjust-batch', ['changes' => [
            ['type' => 'Chiller', 'name' => 'Chiller A', 'delta_kg' => 200],
            ['type' => 'Chiller', 'name' => 'Chiller B', 'delta_kg' => -200],
        ]])->assertOk();

        $this->assertEquals(200, (float) $a->fresh()->occupied_kg);
        $this->assertEquals(100, (float) $b->fresh()->occupied_kg);
    }

    public function test_batch_matches_name_trimmed_case_insensitive(): void
    {
        $a = $this->unit('Chiller A', 0);

        $this->postJson('/api/storage-units/adjust-batch', ['changes' => [
            ['type' => 'Chiller', 'name' => ' chiller a ', 'delta_kg' => 10],
        ]])->assertOk();

        $this->assertEquals(10, (float) $a->fresh()->occupied_kg);
    }

    public function test_batch_with_unknown_name_changes_nothing(): void
    {
        $a = $this->unit('Chiller A', 0);

        $this->postJson('/api/storage-units/adjust-batch', ['changes' => [
            ['type' => 'Chiller', 'name' => 'Chiller A', 'delta_kg' => 200],
            ['type' => 'Chiller', 'name' => 'Ghost', 'delta_kg' => 5],
        ]])->assertStatus(422)->assertSee('Ghost');

        $this->assertEquals(0, (float) $a->fresh()->occupied_kg);
    }

    public function test_adjust_fires_eloquent_updated_event(): void
    {
        $u = $this->unit('A', 0);
        $count = 0;
        Event::listen('eloquent.updated: '.StorageUnit::class, function () use (&$count) {
            $count++;
        });

        $this->postJson("/api/storage-units/{$u->id}/adjust", ['delta_kg' => 1])->assertOk();

        $this->assertSame(1, $count);
    }

    public function test_delta_required_numeric(): void
    {
        $u = $this->unit('A', 0);

        $this->postJson("/api/storage-units/{$u->id}/adjust", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('delta_kg');
    }
}
