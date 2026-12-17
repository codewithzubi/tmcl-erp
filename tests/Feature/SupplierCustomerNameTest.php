<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SupplierCustomerNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_needs_only_a_name(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/suppliers', ['supplier_name' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('supplier_name');
        $id = $this->postJson('/api/suppliers', ['supplier_name' => 'Ali Traders'])->assertCreated()->json('id');

        // The form sends every box; empty ones must not fail the save.
        $empty = ['supplier_name' => 'Ali Traders 2', 'contact_person' => '', 'mobile' => '', 'email' => '',
            'address' => '', 'payment_terms' => '', 'supplier_type' => ''];
        $this->postJson('/api/suppliers', $empty)->assertCreated();
        $this->putJson("/api/suppliers/{$id}", ['supplier_name' => 'Ali Traders', 'contact_person' => '', 'address' => ''])
            ->assertOk();
    }

    // Client list 8-12-2026 point 1 — "+" on the Slaughter form adds a supplier
    // by name; the same name (any case / spaces) is never added twice.
    public function test_supplier_name_is_never_added_twice(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $id = $this->postJson('/api/suppliers', ['supplier_name' => ' Awais Faram '])->assertCreated()
            ->assertJsonPath('supplier_name', 'Awais Faram')->json('id');
        $this->assertNotEmpty(\App\Models\Supplier::find($id)->supplier_code);
        $this->postJson('/api/suppliers', ['supplier_name' => 'awais faram'])
            ->assertStatus(422)->assertJsonValidationErrors('supplier_name');

        // Renaming onto another supplier's name is refused too.
        $other = $this->postJson('/api/suppliers', ['supplier_name' => 'Mudasir Barkat'])->assertCreated()->json('id');
        $this->putJson("/api/suppliers/{$other}", ['supplier_name' => 'AWAIS FARAM'])->assertStatus(422);

        // A same-name pair made before this rule can still be edited.
        $dup = \App\Models\Supplier::find(\Illuminate\Support\Facades\DB::table('suppliers')->insertGetId(array_merge((array) \Illuminate\Support\Facades\DB::table('suppliers')->where('id', $id)->first(), ['id' => null, 'supplier_code' => 'OLD-DUP'])));
        $this->putJson("/api/suppliers/{$dup->id}", ['supplier_name' => 'Awais Faram', 'city' => 'Lahore'])->assertOk();
    }

    public function test_customer_needs_only_a_name(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/customers', ['customer_name' => '   '])
            ->assertStatus(422)->assertJsonValidationErrors('customer_name');
        $this->postJson('/api/customers', ['customer_name' => 'Gulf Foods'])->assertCreated();
    }
}
