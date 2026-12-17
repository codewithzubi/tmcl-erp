<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StorageUnitSetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create());
    }

    private function createUnit(string $type, string $name, $capacity = 5000)
    {
        return $this->postJson('/api/storage-units', [
            'type' => $type,
            'name' => $name,
            'capacity_kg' => $capacity,
        ]);
    }

    public function test_create_chiller_without_temperatures_generates_code(): void
    {
        $this->createUnit('Chiller', 'Chiller 1')
            ->assertCreated()
            ->assertJsonPath('unit_code', 'CH-0001')
            ->assertJsonPath('name', 'Chiller 1');

        $this->assertEquals(0, (float) \App\Models\StorageUnit::first()->occupied_kg);

        $this->createUnit('Chiller', 'Chiller 2')->assertJsonPath('unit_code', 'CH-0002');
        $this->createUnit('Freezer', 'Freezer 1')->assertJsonPath('unit_code', 'FZ-0001');
        $this->createUnit('Blast Freezer', 'BF 1')->assertJsonPath('unit_code', 'BF-0001');
    }

    public function test_duplicate_name_in_same_type_rejected(): void
    {
        $this->createUnit('Chiller', 'Chiller 1')->assertCreated();

        $this->createUnit('Chiller', ' chiller 1 ', 1)
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_same_name_in_other_type_allowed(): void
    {
        $this->createUnit('Chiller', 'Unit 1')->assertCreated();
        $this->createUnit('Freezer', 'Unit 1')->assertCreated();
    }

    public function test_update_keeps_own_name(): void
    {
        $id = $this->createUnit('Chiller', 'Chiller 1')->json('id');

        $this->putJson("/api/storage-units/{$id}", [
            'type' => 'Chiller',
            'name' => 'Chiller 1',
            'capacity_kg' => 6000,
        ])->assertOk();

        $this->assertEquals(6000, (float) \App\Models\StorageUnit::find($id)->capacity_kg);
    }

    public function test_type_and_name_required(): void
    {
        $this->postJson('/api/storage-units', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['type', 'name'])
            ->assertJsonMissingValidationErrors(['capacity_kg']);
    }

    // Client list 8-12-2026 point 39 — no capacity in the setups any more.
    public function test_saved_without_capacity_and_old_value_kept(): void
    {
        $id = $this->postJson('/api/storage-units', ['type' => 'Chiller', 'name' => 'No cap'])->assertCreated()->json('id');
        $this->assertEquals(0, (float) \App\Models\StorageUnit::find($id)->capacity_kg);

        $old = $this->createUnit('Freezer', 'Old one', 7000)->json('id');
        $this->putJson("/api/storage-units/{$old}", ['type' => 'Freezer', 'name' => 'Old one renamed'])->assertOk();
        $this->assertEquals(7000, (float) \App\Models\StorageUnit::find($old)->capacity_kg);
    }
}
