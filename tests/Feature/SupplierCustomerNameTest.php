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

    public function test_customer_needs_only_a_name(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/customers', ['customer_name' => '   '])
            ->assertStatus(422)->assertJsonValidationErrors('customer_name');
        $this->postJson('/api/customers', ['customer_name' => 'Gulf Foods'])->assertCreated();
    }
}
