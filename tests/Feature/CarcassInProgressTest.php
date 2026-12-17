<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CarcassInProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_lock_save_then_final_save_and_approve(): void
    {
        $role = Role::create(['name' => 'Admin', 'permissions' => ['fullAccess' => true, 'modules' => []]]);
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id]));
        $slaughterId = DB::table('slaughter_records')->insertGetId([
            'animal_code' => 'A-1', 'animal_sequence_number' => 1, 'slaughter_date' => '2026-12-01',
            'slaughter_operator' => 'op', 'processing_status' => 'In Progress',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $body = [
            'slaughter_record_id' => $slaughterId, 'carcass_animal_id' => '01/A', 'hanging_weight' => 40,
            'manual_override' => true, 'weight_date_time' => '2026-12-01 10:00:00', 'scale_id' => 'N/A', 'left_fore_quarter' => 40, 'right_fore_quarter' => 0,
            'left_hind_quarter' => 0, 'right_hind_quarter' => 0, 'final_carcass_weight' => 40,
            'piece_weight_locks' => ['FQ2' => true], 'in_progress' => true, 'hook_weight' => 2.3, // FQ2 = left fore (40 kg)
        ];

        $id = $this->postJson('/api/carcass-weight-records', $body)->assertCreated()->assertJsonPath('in_progress', true)->json('id');

        $this->postJson("/api/carcass-weight-records/{$id}/approve")->assertStatus(422);

        // Next lock updates the same record; the final Save clears in_progress.
        $this->putJson("/api/carcass-weight-records/{$id}", ['right_fore_quarter' => 38, 'hanging_weight' => 78, 'final_carcass_weight' => 78] + $body)
            ->assertOk()->assertJsonPath('in_progress', true);
        $this->putJson("/api/carcass-weight-records/{$id}", ['in_progress' => false] + $body)
            ->assertOk()->assertJsonPath('in_progress', false);
        $this->assertSame(1, DB::table('carcass_weight_records')->count());

        $this->postJson("/api/carcass-weight-records/{$id}/approve")->assertOk()->assertJsonPath('supervisor_approval', 'Approved');
    }

    public function test_old_clients_without_the_field_save_complete_records(): void
    {
        $role = Role::create(['name' => 'Admin', 'permissions' => ['fullAccess' => true, 'modules' => []]]);
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id]));
        $slaughterId = DB::table('slaughter_records')->insertGetId([
            'animal_code' => 'A-2', 'animal_sequence_number' => 2, 'slaughter_date' => '2026-12-01',
            'slaughter_operator' => 'op', 'processing_status' => 'In Progress',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = $this->postJson('/api/carcass-weight-records', [
            'slaughter_record_id' => $slaughterId, 'hanging_weight' => 100, 'manual_override' => false, 'weight_date_time' => '2026-12-01 10:00:00', 'scale_id' => 'N/A',
        ])->assertCreated()->json('id');
        $this->assertSame(0, (int) DB::table('carcass_weight_records')->where('id', $id)->value('in_progress'));
    }
}
