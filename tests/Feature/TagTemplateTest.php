<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TagTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// 15 Dec 2026 — Setups > Carton Tag Templates.
class TagTemplateTest extends TestCase
{
    use RefreshDatabase;

    private function body(array $extra = []): array
    {
        return $extra + [
            'name' => 'Big label', 'width_mm' => 100, 'height_mm' => 75, 'copies' => 2,
            'elements' => [
                ['key' => 'logo', 'x' => 2, 'y' => 2, 'w' => 12, 'h' => 12],
                ['key' => 'carton_id', 'x' => 16, 'y' => 6, 'size' => 12, 'bold' => true, 'label' => true],
                ['key' => 'text', 'x' => 2, 'y' => 70, 'size' => 7, 'text' => 'Keep frozen at -18 °C'],
            ],
        ];
    }

    public function test_save_change_default_and_delete(): void
    {
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::create(['name' => 'Admin', 'permissions' => ['fullAccess' => true, 'modules' => []]])->id]));
        $a = $this->postJson('/api/tag-templates', $this->body(['is_default' => true]))->assertCreated()->json();
        $b = $this->postJson('/api/tag-templates', $this->body(['name' => 'Small', 'width_mm' => 75, 'height_mm' => 50, 'is_default' => true]))->assertCreated()->json();
        $this->assertFalse(TagTemplate::find($a['id'])->is_default, 'only one default');
        $this->assertSame('Keep frozen at -18 °C', TagTemplate::find($b['id'])->elements[2]['text']);

        $this->postJson('/api/tag-templates', $this->body(['width_mm' => 5]))->assertStatus(422);
        $this->postJson('/api/tag-templates', $this->body(['elements' => [['key' => 'password', 'x' => 1, 'y' => 1]]]))->assertStatus(422);

        $this->putJson("/api/tag-templates/{$a['id']}", $this->body(['name' => 'Big label 2']))->assertOk()->assertJsonPath('name', 'Big label 2');
        $this->deleteJson("/api/tag-templates/{$b['id']}")->assertNoContent();
        $this->assertSame(['Big label 2'], $this->getJson('/api/tag-templates')->json('*.name'));
    }

    public function test_needs_the_setups_page_permission(): void
    {
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::create(['name' => 'Viewer', 'permissions' => ['fullAccess' => false, 'modules' => [
            'setups' => ['carton-tag-templates' => ['view' => true, 'add' => false, 'edit' => false, 'delete' => false]],
        ]]])->id]));
        $this->postJson('/api/tag-templates', $this->body())->assertForbidden();
    }
}
