<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DoctorMeatCheckerTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(): void
    {
        Sanctum::actingAs(User::factory()->create());
    }

    public function test_doctor_create_generates_code(): void
    {
        $this->signIn();

        $this->postJson('/api/doctors', ['name' => 'Dr Ali'])
            ->assertCreated()
            ->assertJsonPath('doctor_code', 'DOC-0001');
        $this->postJson('/api/doctors', ['name' => 'Dr Sara'])
            ->assertJsonPath('doctor_code', 'DOC-0002');
    }

    public function test_meat_checker_create_generates_code(): void
    {
        $this->signIn();

        $this->postJson('/api/meat-checkers', ['name' => 'Bilal'])
            ->assertCreated()
            ->assertJsonPath('meat_checker_code', 'MC-0001');
    }

    public function test_doctor_name_unique_trimmed_case_insensitive(): void
    {
        $this->signIn();

        $this->postJson('/api/doctors', ['name' => 'Dr Ali'])->assertCreated();
        $this->postJson('/api/doctors', ['name' => ' dr ali'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_meat_checker_name_unique(): void
    {
        $this->signIn();

        $this->postJson('/api/meat-checkers', ['name' => 'Bilal'])->assertCreated();
        $this->postJson('/api/meat-checkers', ['name' => 'BILAL '])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_list_hides_attachment_data_show_includes_it(): void
    {
        $this->signIn();

        $id = $this->postJson('/api/doctors', [
            'name' => 'Dr Ali',
            'attachment_name' => 'a.pdf',
            'attachment_file_data' => 'data:application/pdf;base64,AAA',
        ])->assertCreated()->json('id');

        $list = $this->getJson('/api/doctors')->assertOk()->json();
        $this->assertSame('a.pdf', $list[0]['attachment_name']);
        $this->assertArrayNotHasKey('attachment_file_data', $list[0]);

        $this->getJson("/api/doctors/{$id}")
            ->assertOk()
            ->assertJsonPath('attachment_file_data', 'data:application/pdf;base64,AAA');
    }

    public function test_update_without_attachment_keeps_it(): void
    {
        $this->signIn();

        $id = $this->postJson('/api/doctors', [
            'name' => 'Dr Ali',
            'attachment_file_data' => 'data:application/pdf;base64,AAA',
        ])->json('id');

        $this->putJson("/api/doctors/{$id}", ['name' => 'Dr Ali', 'phone_no' => '1'])->assertOk();

        $this->getJson("/api/doctors/{$id}")
            ->assertJsonPath('phone_no', '1')
            ->assertJsonPath('attachment_file_data', 'data:application/pdf;base64,AAA');

        $this->putJson("/api/doctors/{$id}", ['name' => 'Dr Ali', 'attachment_file_data' => null])->assertOk();
        $this->getJson("/api/doctors/{$id}")->assertJsonPath('attachment_file_data', null);
    }

    public function test_unauthenticated_rejected(): void
    {
        $this->getJson('/api/doctors')->assertUnauthorized();
        $this->getJson('/api/meat-checkers')->assertUnauthorized();
    }
}
