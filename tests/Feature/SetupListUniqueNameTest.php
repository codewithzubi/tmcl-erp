<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SetupListUniqueNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_same_name_is_saved_once(): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach (['/api/breeds', '/api/species', '/api/genders', '/api/offal-collectors'] as $url) {
            $id = $this->postJson($url, ['name' => 'Sahiwal'])->assertCreated()->json('id');
            // An upload sent again (or the same name typed differently) adds nothing.
            $this->postJson($url, ['name' => ' sahiwal '])->assertStatus(422)->assertJsonValidationErrors('name');
            $this->postJson($url, ['name' => ''])->assertStatus(422);
            $this->assertCount(1, $this->getJson($url)->json(), $url);
            // Saving the same record again keeps its own name.
            $this->putJson("{$url}/{$id}", ['name' => 'Sahiwal'])->assertOk();
        }
    }
}
