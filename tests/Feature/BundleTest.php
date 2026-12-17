<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 12 Dec 2026 — GET /bundle answers many lists in one request, each exactly as on its own. */
class BundleTest extends TestCase
{
    use RefreshDatabase;

    private function token(): string
    {
        $role = Role::create(['name' => 'R'.uniqid(), 'permissions' => ['fullAccess' => true, 'modules' => []]]);

        return User::factory()->create(['role_id' => $role->id])->createToken('t')->plainTextToken;
    }

    public function test_each_part_matches_the_list_asked_on_its_own(): void
    {
        $auth = ['Authorization' => 'Bearer '.$this->token(), 'Accept' => 'application/json'];
        $this->withHeaders($auth)->postJson('/api/genders', ['name' => 'Male', 'code' => 'M'])->assertCreated();
        $this->withHeaders($auth)->postJson('/api/suppliers', ['supplier_name' => 'Ali'])->assertCreated();

        $paths = ['/genders', '/suppliers', '/custom-field-definitions?module=Slaughter', '/no-such-list'];
        $bundle = $this->withHeaders($auth)->getJson('/api/bundle?paths='.urlencode(implode(',', $paths)))
            ->assertOk()->json();

        foreach (['/genders', '/suppliers', '/custom-field-definitions?module=Slaughter'] as $path) {
            $this->assertSame(200, $bundle[$path]['status'], $path);
            $alone = $this->withHeaders($auth)->getJson('/api'.$path)->json();
            $this->assertEquals($alone, $bundle[$path]['body'], $path);
        }
        $this->assertSame('Male', $bundle['/genders']['body'][0]['name']);
        $this->assertSame(404, $bundle['/no-such-list']['status']);
    }

    public function test_needs_login_and_refuses_odd_paths(): void
    {
        $this->getJson('/api/bundle?paths=/genders')->assertUnauthorized();

        $auth = ['Authorization' => 'Bearer '.$this->token(), 'Accept' => 'application/json'];
        $bundle = $this->withHeaders($auth)
            ->getJson('/api/bundle?paths='.urlencode('/bundle?paths=/genders,/../genders,http://x.test/a'))
            ->assertOk()->json();
        foreach ($bundle as $part) {
            $this->assertSame(400, $part['status']);
        }
        $this->withHeaders($auth)->getJson('/api/bundle')->assertStatus(422);
    }
}
