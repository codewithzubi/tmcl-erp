<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// 15 Dec 2026 — the bell gets the work itself: animals waiting for approval,
// weights typed by hand, deletes, End Slaughter / Reopen. To admins and
// approvers, never to the person who did it.
class BellNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private int $slaughterId;

    private User $actor;

    private User $approver;

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $full = Role::create(['name' => 'Admin', 'permissions' => ['fullAccess' => true, 'modules' => []]]);
        $this->actor = User::factory()->create(['role_id' => $full->id]);
        $this->approver = User::factory()->create(['role_id' => Role::create(['name' => 'Supervisor', 'permissions' => ['fullAccess' => false, 'modules' => [
            'carcass-weight' => ['carcass-weight' => ['view' => true, 'add' => false, 'edit' => false, 'delete' => false, 'custom' => ['approve' => true]]],
        ]]])->id]);
        $this->worker = User::factory()->create(['role_id' => Role::create(['name' => 'Weigher', 'permissions' => ['fullAccess' => false, 'modules' => [
            'carcass-weight' => ['carcass-weight' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => false, 'custom' => []]],
        ]]])->id]);
        Sanctum::actingAs($this->actor);
        $this->slaughterId = DB::table('slaughter_records')->insertGetId([
            'animal_code' => 'SLT-9', 'animal_sequence_number' => 1, 'slaughter_date' => '2026-12-03',
            'slaughter_operator' => 'op', 'processing_status' => 'In Progress',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function create(int $serial, bool $inProgress = false): int
    {
        return $this->postJson('/api/carcass-weight-records', [
            'slaughter_record_id' => $this->slaughterId, 'carcass_animal_id' => "{$serial}/Cow/Cow/2026-12-03/Naeem/CIS",
            'hanging_weight' => 140, 'manual_override' => true, 'weight_date_time' => '2026-12-03 10:00:00', 'scale_id' => 'N/A',
            'right_fore_quarter' => 36.4, 'left_fore_quarter' => 33.9, 'right_hind_quarter' => 0, 'left_hind_quarter' => 0,
            'final_carcass_weight' => 70.3, 'hook_weight' => 2.3, 'cut_type' => 'Quarter',
            'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true], 'piece_hook_weights' => ['FQ1' => 2.3, 'FQ2' => 2.3],
            'in_progress' => $inProgress,
        ])->assertCreated()->json('id');
    }

    private function bell(User $user): array
    {
        Sanctum::actingAs($user);
        $list = $this->getJson('/api/notifications')->assertOk()->json();
        Sanctum::actingAs($this->actor);

        return $list;
    }

    private function signer(string $email, array $custom, array $page = []): array
    {
        User::factory()->create([
            'email' => $email, 'password' => Hash::make('pw-'.$email),
            'role_id' => Role::create(['name' => 'R '.$email, 'permissions' => ['fullAccess' => false, 'modules' => [
                'carcass-weight' => ['carcass-weight' => $page + ['view' => true, 'add' => true, 'edit' => true, 'delete' => false, 'custom' => $custom]],
            ]]])->id,
        ]);

        return ['authorizer_email' => $email, 'authorizer_password' => 'pw-'.$email];
    }

    public function test_animals_waiting_for_approval_make_one_reminder_per_slaughter(): void
    {
        $this->create(1, inProgress: true);
        $this->assertSame([], $this->bell($this->approver), 'still being weighed: nothing yet');

        $a = $this->create(2);
        $b = $this->create(3);
        $bell = $this->bell($this->approver);
        $this->assertCount(1, $bell);
        $this->assertSame('Approval waiting: SLT-9', $bell[0]['title']);
        $this->assertStringContainsString('2 animal(s)', $bell[0]['description']);
        $this->assertFalse($bell[0]['read']);
        $this->assertSame([], $this->bell($this->actor), 'not to the person who did it');
        $this->assertSame([], $this->bell($this->worker), 'not to users without Approve');

        // Approving one: the count goes down; both: the reminder is done.
        $this->postJson("/api/carcass-weight-records/{$a}/approve")->assertOk();
        $this->assertStringContainsString('1 animal(s)', $this->bell($this->approver)[0]['description']);
        $this->postJson("/api/carcass-weight-records/{$b}/approve")->assertOk();
        $bell = $this->bell($this->approver);
        $this->assertCount(1, $bell);
        $this->assertTrue($bell[0]['read']);
    }

    public function test_hand_edit_delete_and_reopen_reach_the_bell(): void
    {
        $id = $this->create(5);
        $editor = $this->signer('edit@test.local', ['edit-locked-weight' => true]);
        $this->postJson("/api/carcass-weight-records/{$id}/edit-piece", ['piece' => 'FQ1', 'weight' => 35, 'reason' => 'scale slipped'] + $editor)->assertOk();

        $deleter = $this->signer('del@test.local', [], ['delete' => true]);
        $this->deleteJson("/api/carcass-weight-records/{$id}", ['reason' => 'weighed twice'] + $deleter)->assertNoContent();

        $kept = $this->create(6);
        DB::table('carcass_weight_records')->where('id', $kept)->update([
            'right_hind_quarter' => 30, 'left_hind_quarter' => 31,
            'piece_weight_locks' => json_encode(['FQ1' => true, 'FQ2' => true, 'HQ1' => true, 'HQ2' => true]),
            'piece_hook_weights' => json_encode(['FQ1' => 2.3, 'FQ2' => 2.3, 'HQ1' => 2.3, 'HQ2' => 2.3]),
        ]);
        $this->postJson("/api/carcass-weight-records/{$kept}/approve")->assertOk();
        $this->putJson("/api/slaughter-records/{$this->slaughterId}", ['processing_status' => 'Completed'])->assertOk()
            ->assertJsonPath('processing_status', 'Completed');
        $opener = User::factory()->create(['email' => 'boss@test.local', 'password' => Hash::make('pw-boss')]);
        $this->postJson("/api/slaughter-records/{$this->slaughterId}/reopen", ['authorizer_email' => $opener->email, 'authorizer_password' => 'pw-boss'])->assertOk();

        $titles = array_column($this->bell($this->approver), 'title');
        $this->assertContains('Weight changed by hand', $titles);
        $this->assertContains('Deleted in Carcass Weight', $titles);
        $this->assertContains('Slaughter reopened', $titles);
        $this->assertContains('End Slaughter done', $titles);
        $byTitle = collect($this->bell($this->approver))->keyBy('title');
        $this->assertStringContainsString('from 36.40 kg to 35.00 kg', $byTitle['Weight changed by hand']['description']);
        $this->assertStringContainsString('scale slipped', $byTitle['Weight changed by hand']['description']);
        $this->assertStringContainsString('weighed twice', $byTitle['Deleted in Carcass Weight']['description']);
        $this->assertStringContainsString('SLT-9', $byTitle['Slaughter reopened']['description']);
    }

    public function test_a_failed_request_makes_no_notification_and_others_cannot_mark_yours(): void
    {
        $deleter = $this->signer('del@test.local', [], ['delete' => true]);
        $id = $this->create(7);
        DB::table('slaughter_records')->update(['processing_status' => 'Completed']);
        $this->deleteJson("/api/carcass-weight-records/{$id}", ['reason' => 'test'] + $deleter)->assertStatus(409);
        $this->assertSame(0, AppNotification::where('title', 'like', 'Deleted%')->count());

        $mine = AppNotification::create(['user_id' => $this->approver->id, 'category' => 'Alert', 'title' => 'x', 'description' => 'y']);
        Sanctum::actingAs($this->worker);
        $this->postJson("/api/notifications/{$mine->id}/mark-read")->assertNotFound();
        $this->assertFalse($mine->fresh()->read);
    }
}
