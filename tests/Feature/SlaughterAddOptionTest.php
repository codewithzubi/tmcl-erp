<?php

namespace Tests\Feature;

use App\Models\Breed;
use App\Models\CustomFieldDefinition;
use App\Models\Gender;
use App\Models\Role;
use App\Models\SlaughterRecord;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Client list 8-12-2026 points 5-6 — "+" on Carcass Weight's Change Animal
 * Selection adds an option to the Slaughter ID (and to Setups when new).
 */
class SlaughterAddOptionTest extends TestCase
{
    use RefreshDatabase;

    private function slaughter(array $extra = []): int
    {
        return DB::table('slaughter_records')->insertGetId(array_merge([
            'animal_code' => 'SLT-AO', 'animal_sequence_number' => 1, 'slaughter_date' => '2026-12-01',
            'slaughter_operator' => 'op', 'processing_status' => 'In Progress',
            'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    private function actingWith(array $permissions): void
    {
        $role = Role::create(['name' => 'R'.uniqid(), 'permissions' => $permissions]);
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id]));
    }

    public function test_new_and_existing_options_are_added_to_slaughter_and_setups(): void
    {
        $this->actingWith(['fullAccess' => true, 'modules' => []]);
        $id = $this->slaughter(['gender' => 'Cow', 'breed' => 'Oser']);
        Gender::create(['name' => 'Cow']);
        Breed::create(['name' => 'Sahiwal']);

        // Existing setup breed (any case) — joined to the slaughter, not created again.
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'breed', 'value' => ' sahiwal '])
            ->assertOk()->assertJsonPath('added.name', 'Sahiwal')->assertJsonPath('added.created', false)
            ->assertJsonPath('record.breed', 'Oser, Sahiwal');
        $this->assertSame(1, Breed::whereRaw('LOWER(name) = ?', ['sahiwal'])->count());

        // New gender — created in Setups too; adding it again changes nothing.
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'gender', 'value' => 'Bull'])
            ->assertOk()->assertJsonPath('added.created', true)->assertJsonPath('record.gender', 'Cow, Bull');
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'gender', 'value' => 'BULL'])
            ->assertOk()->assertJsonPath('record.gender', 'Cow, Bull');
        $this->assertSame(1, Gender::where('name', 'Bull')->count());

        // Age goes into the Slaughter option list (made with defaults if missing).
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'age', 'value' => '4-5 Years'])
            ->assertOk()->assertJsonPath('record.age', '4-5 Years');
        $options = CustomFieldDefinition::where('module', 'Slaughter')->where('field_key', 'age')->first()->options;
        $this->assertContains('Under 1 Year', $options);
        $this->assertContains('4-5 Years', $options);

        // A comma would split the stored list — refused.
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'teeth', 'value' => '2, 4'])
            ->assertStatus(422);
    }

    public function test_supplier_from_setups_or_new_by_name(): void
    {
        $this->actingWith(['fullAccess' => true, 'modules' => []]);
        $ali = $this->postJson('/api/suppliers', ['supplier_name' => 'Ali'])->json('id');
        $naeem = $this->postJson('/api/suppliers', ['supplier_name' => 'Naeem'])->json('id');
        $id = $this->slaughter(['supplier_id' => $ali]);   // old record: supplier_ids empty

        // Point 6 — a supplier already in Setups brought in by id.
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'supplier', 'supplier_id' => $naeem])
            ->assertOk()->assertJsonPath('record.supplier_ids', [$ali, $naeem]);

        // Point 5 — a new name creates the supplier (name only) and adds it.
        $res = $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'supplier', 'value' => 'Awais'])
            ->assertOk()->assertJsonPath('added.created', true);
        $new = Supplier::where('supplier_name', 'Awais')->firstOrFail();
        $this->assertNotEmpty($new->supplier_code);
        $this->assertSame([$ali, $naeem, $new->id], $res->json('record.supplier_ids'));

        // An existing name typed in is used, not duplicated.
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'supplier', 'value' => 'naeem'])
            ->assertOk()->assertJsonPath('added.created', false)->assertJsonPath('record.supplier_ids', [$ali, $naeem, $new->id]);
        $this->assertSame(3, Supplier::count());
    }

    // Point 15 — Edit Table Details' Customer: any customer from Setups, or a new one by name.
    public function test_customer_from_setups_or_new_by_name(): void
    {
        $this->actingWith(['fullAccess' => true, 'modules' => []]);
        $metro = $this->postJson('/api/customers', ['customer_name' => 'Metro'])->json('id');
        $gulf = $this->postJson('/api/customers', ['customer_name' => 'Gulf'])->json('id');
        $id = $this->slaughter(['customer_id' => $metro]);

        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'customer', 'customer_id' => $gulf])
            ->assertOk()->assertJsonPath('record.customer_ids', [$metro, $gulf])->assertJsonPath('added.name', 'Gulf');
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'customer', 'value' => 'gulf'])
            ->assertOk()->assertJsonPath('added.created', false)->assertJsonPath('record.customer_ids', [$metro, $gulf]);
        $res = $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'customer', 'value' => 'New Buyer'])
            ->assertOk()->assertJsonPath('added.created', true);
        $new = \App\Models\Customer::where('customer_name', 'New Buyer')->firstOrFail();
        $this->assertNotEmpty($new->customer_code);
        $this->assertSame([$metro, $gulf, $new->id], $res->json('record.customer_ids'));
    }

    public function test_permissions_and_ended_slaughter(): void
    {
        $id = $this->slaughter();
        Breed::create(['name' => 'Sahiwal']);

        // No Carcass Weight add / edit — refused.
        $this->actingWith(['fullAccess' => false, 'modules' => ['carcass-weight' => ['carcass-weight' => ['view' => true]]]]);
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'breed', 'value' => 'Sahiwal'])->assertForbidden();

        // Carcass Weight edit only: existing setup option OK, a new one needs Setups > Breed > Add.
        $this->actingWith(['fullAccess' => false, 'modules' => ['carcass-weight' => ['carcass-weight' => ['edit' => true]]]]);
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'breed', 'value' => 'Sahiwal'])->assertOk();
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'breed', 'value' => 'Cholistani'])->assertForbidden();
        $this->assertSame(0, Breed::where('name', 'Cholistani')->count());

        $this->actingWith(['fullAccess' => false, 'modules' => [
            'carcass-weight' => ['carcass-weight' => ['edit' => true]], 'setups' => ['breed' => ['add' => true]],
        ]]);
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'breed', 'value' => 'Cholistani'])->assertOk()
            ->assertJsonPath('record.breed', 'Sahiwal, Cholistani');

        // Ended slaughter — reopen first.
        SlaughterRecord::whereKey($id)->update(['processing_status' => 'Completed']);
        $this->postJson("/api/slaughter-records/{$id}/add-option", ['field' => 'breed', 'value' => 'Sahiwal'])->assertStatus(422);
    }
}
