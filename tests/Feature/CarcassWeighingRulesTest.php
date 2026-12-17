<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Dec 2026 — the server keeps the weighing rules whatever app version sends
// the save (the 3-9 Dec problems: hook change moved locked pieces, the same
// animal saved 12 times, 0 kg pieces locked, deleted animal left no trace).
class CarcassWeighingRulesTest extends TestCase
{
    use RefreshDatabase;

    private int $slaughterId;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'Operator', 'permissions' => ['fullAccess' => true, 'modules' => []]]);
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id]));
        $this->slaughterId = DB::table('slaughter_records')->insertGetId([
            'animal_code' => 'T-1', 'animal_sequence_number' => 1, 'slaughter_date' => '2026-12-03',
            'slaughter_operator' => 'op', 'processing_status' => 'In Progress',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** One animal, net weights (hook 2.3 already taken off), FQ1+FQ2 locked. */
    private function body(array $over = []): array
    {
        return array_replace([
            'slaughter_record_id' => $this->slaughterId, 'carcass_animal_id' => '61/Cow/Cow/2026-12-03/Naeem/CIS',
            'hanging_weight' => 140, 'manual_override' => true, 'weight_date_time' => '2026-12-03 10:00:00', 'scale_id' => 'N/A',
            'right_fore_quarter' => 36.4, 'left_fore_quarter' => 33.9, 'right_hind_quarter' => 0, 'left_hind_quarter' => 0,
            'final_carcass_weight' => 70.3, 'hook_weight' => 2.3, 'cut_type' => 'Quarter',
            'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true],
            'piece_hook_weights' => ['FQ1' => 2.3, 'FQ2' => 2.3],
            'in_progress' => true,
        ], $over);
    }

    private function create(array $over = []): int
    {
        return $this->postJson('/api/carcass-weight-records', $this->body($over))->assertCreated()->json('id');
    }

    /** A person with the given Carcass Weight permissions, signing on the spot. */
    private function signer(string $email, array $page): array
    {
        User::factory()->create([
            'email' => $email, 'password' => Hash::make('pw-'.$email),
            'role_id' => Role::create(['name' => 'R '.$email, 'permissions' => ['fullAccess' => false, 'modules' => [
                'carcass-weight' => ['carcass-weight' => $page + ['view' => true, 'add' => true, 'edit' => true, 'delete' => false, 'custom' => []]],
            ]]])->id,
        ]);

        return ['authorizer_email' => $email, 'authorizer_password' => 'pw-'.$email];
    }

    private function rows(): int
    {
        return DB::table('carcass_weight_records')->count();
    }

    public function test_hook_change_cannot_move_locked_pieces(): void
    {
        $id = $this->create();
        // 3 Dec: hook 0 -> 2.3 re-worked every locked piece.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['right_fore_quarter' => 34.1, 'left_fore_quarter' => 31.6, 'hook_weight' => 4.6]))
            ->assertStatus(422)
            ->assertJsonFragment(['Piece FQ1 of animal 61 is locked at 36.40 kg — it cannot be changed to 34.10 kg.']);
        $this->assertEquals(36.4, (float) DB::table('carcass_weight_records')->value('right_fore_quarter'));

        // Unlocked pieces still change freely, and the locked hooks are kept.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body([
            'right_hind_quarter' => 30.2, 'hook_weight' => 4.6, 'piece_hook_weights' => ['FQ1' => 4.6, 'FQ2' => 4.6, 'HQ1' => 4.6],
        ]))->assertOk()->assertJsonPath('piece_hook_weights.FQ1', 2.3)->assertJsonPath('piece_hook_weights.HQ1', 4.6);
    }

    public function test_a_lock_cannot_be_removed_by_a_save(): void
    {
        $id = $this->create();
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['piece_weight_locks' => ['FQ1' => true]]))->assertStatus(422);
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['piece_weight_locks' => null]))->assertStatus(422);
        // A save that does not mention locks at all keeps them.
        $this->putJson("/api/carcass-weight-records/{$id}", ['slaughter_record_id' => $this->slaughterId, 'hanging_weight' => 140, 'manual_override' => true, 'teeth' => '4'])->assertOk();
        $this->assertSame(['FQ1' => true, 'FQ2' => true], json_decode(DB::table('carcass_weight_records')->value('piece_weight_locks'), true));
    }

    public function test_cut_type_cannot_change_after_a_lock(): void
    {
        $id = $this->create();
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['cut_type' => 'Dual']))->assertStatus(422);
    }

    public function test_piece_under_two_kg_cannot_be_locked(): void
    {
        // 3 Dec animal 110: the scale had only the hook (reading 2.3, net 0).
        $this->postJson('/api/carcass-weight-records', $this->body(['left_fore_quarter' => 0]))
            ->assertStatus(422)
            ->assertJsonFragment(['Piece FQ2 of animal 61 cannot be locked at 0.00 kg: under 2 kg means there was no piece on the scale (only the hook).']);
        $this->assertSame(0, $this->rows());

        $id = $this->create();
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['right_hind_quarter' => 1.9, 'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true, 'HQ1' => true]]))->assertStatus(422);
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['right_hind_quarter' => 2, 'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true, 'HQ1' => true]]))->assertOk();
    }

    public function test_same_save_sent_twice_keeps_one_record(): void
    {
        $first = $this->create(['client_uuid' => 'row-61']);
        // Retry after a timeout: same id, now with HQ1 locked too.
        $second = $this->postJson('/api/carcass-weight-records', $this->body([
            'client_uuid' => 'row-61', 'right_hind_quarter' => 30.2, 'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true, 'HQ1' => true],
        ]))->assertOk()->json('id');
        $this->assertSame($first, $second);
        $this->assertSame(1, $this->rows());
        $this->assertEquals(30.2, (float) DB::table('carcass_weight_records')->value('right_hind_quarter'));
    }

    public function test_older_app_sending_the_same_animal_again_does_not_add_it(): void
    {
        // 4 Dec: 1.0.2 made 12 records for animal 61 while the server was slow.
        $first = $this->create();
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame($first, $this->postJson('/api/carcass-weight-records', $this->body())->assertOk()->json('id'));
        }
        $this->assertSame(1, $this->rows());
        // A different serial is a different animal.
        $this->create(['carcass_animal_id' => '62/Cow/Cow/2026-12-03/Naeem/CIS']);
        $this->assertSame(2, $this->rows());
    }

    public function test_another_laptop_cannot_add_a_serial_already_used(): void
    {
        $this->create(['client_uuid' => 'laptop-a']);
        $this->postJson('/api/carcass-weight-records', $this->body(['client_uuid' => 'laptop-b']))
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'Animal 61 already has a record on this Slaughter ID (saved on another PC?). Refresh the list and check the serial number.']);
        $this->assertSame(1, $this->rows());
    }

    public function test_delete_only_hides_the_animal_and_is_logged(): void
    {
        $id = $this->create(['client_uuid' => 'row-61']);
        $deleter = $this->signer('del@test.local', ['delete' => true]);
        $this->deleteJson("/api/carcass-weight-records/{$id}", ['reason' => 'weighed twice'] + $deleter)->assertNoContent();

        $row = DB::table('carcass_weight_records')->where('id', $id)->first();
        $this->assertNotNull($row->deleted_at);
        $this->assertSame('weighed twice', $row->delete_reason);
        $this->assertSame([], $this->getJson('/api/carcass-weight-records')->assertOk()->json());
        $this->getJson("/api/carcass-weight-records/{$id}")->assertNotFound();
        $this->deleteJson("/api/carcass-weight-records/{$id}", ['reason' => 'again'] + $deleter)->assertNotFound();
        $this->assertStringContainsString('weighed twice', DB::table('event_logs')->where('action', 'Delete')->value('new_value'));

        // A laptop that still has it sends it again: refused, not re-added.
        $this->postJson('/api/carcass-weight-records', $this->body(['client_uuid' => 'row-61']))->assertStatus(409);
        // The serial is free again for a real re-weigh from a new row.
        $this->create(['client_uuid' => 'row-61-again']);
    }

    // Dec 2026 step 5 — a delete needs the deleter's own password, a role
    // with Delete, and a reason (an older app sending none is refused).
    public function test_delete_needs_password_permission_and_reason(): void
    {
        $id = $this->create();
        $weigher = $this->signer('w@test.local', []);
        $deleter = $this->signer('d@test.local', ['delete' => true]);
        $url = "/api/carcass-weight-records/{$id}";

        $this->deleteJson($url)->assertStatus(422);                                    // old app: nothing sent
        $this->deleteJson($url, ['reason' => 'weighed twice'])->assertStatus(422);     // no password
        $this->deleteJson($url, ['reason' => 'weighed twice'] + $weigher)->assertForbidden();
        $this->deleteJson($url, $deleter)->assertStatus(422);                          // no reason
        $this->assertSame(1, $this->getJson('/api/carcass-weight-records')->assertOk()->json('0.id') ? 1 : 0);

        $this->deleteJson($url, ['reason' => 'weighed twice'] + $deleter)->assertNoContent();
        $deleterId = User::where('email', 'd@test.local')->value('id');
        $this->assertSame($deleterId, DB::table('carcass_weight_records')->where('id', $id)->value('deleted_by'));
        $this->assertSame($deleterId, DB::table('event_logs')->where('action', 'Delete')->value('user_id'));
    }

    public function test_bulk_delete_hides_all_with_one_password(): void
    {
        $a = $this->create(['carcass_animal_id' => '1/x']);
        $b = $this->create(['carcass_animal_id' => '2/x']);
        $c = $this->create(['carcass_animal_id' => '3/x']);
        $deleter = $this->signer('d@test.local', ['delete' => true]);

        $this->postJson('/api/carcass-weight-records/bulk-delete', ['ids' => [$a, $b], 'reason' => 'wrong slaughter ID'] + $this->signer('w@test.local', []))
            ->assertForbidden();
        $this->postJson('/api/carcass-weight-records/bulk-delete', ['ids' => [$a, $b], 'reason' => 'wrong slaughter ID'] + $deleter)
            ->assertOk()->assertJsonPath('deleted', [$a, $b]);

        $this->assertSame([$c], array_column($this->getJson('/api/carcass-weight-records')->json(), 'id'));
        $this->assertSame(2, DB::table('event_logs')->where('action', 'Delete')->count());
    }

    public function test_restore_needs_its_permission_and_refuses_a_double(): void
    {
        $id = $this->create(['client_uuid' => 'row-61']);
        $this->deleteJson("/api/carcass-weight-records/{$id}", ['reason' => 'by mistake'] + $this->signer('d@test.local', ['delete' => true]))->assertNoContent();
        $restorer = $this->signer('r@test.local', ['custom' => ['restore-deleted-weight' => true]]);

        // The list: shown to someone allowed (the test user has full access) with who / why.
        $this->getJson('/api/carcass-weight-records/deleted')->assertOk()
            ->assertJsonPath('0.id', $id)->assertJsonPath('0.delete_reason', 'by mistake')->assertJsonPath('0.deleted_by_name', User::where('email', 'd@test.local')->value('name'));
        Sanctum::actingAs(User::where('email', 'r@test.local')->first());
        $this->getJson('/api/carcass-weight-records/deleted')->assertOk();
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::create(['name' => 'Plain', 'permissions' => ['fullAccess' => false, 'modules' => []]])->id]));
        $this->getJson('/api/carcass-weight-records/deleted')->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::create(['name' => 'Full', 'permissions' => ['fullAccess' => true, 'modules' => []]])->id]));

        $url = "/api/carcass-weight-records/{$id}/restore";
        $this->postJson($url, ['reason' => 'was right'] + $this->signer('w@test.local', []))->assertForbidden();
        $this->postJson($url, $restorer)->assertStatus(422);

        // Weighed again meanwhile -> restoring would make it double.
        $again = $this->create(['client_uuid' => 'row-61-new']);
        $this->postJson($url, ['reason' => 'was right'] + $restorer)->assertStatus(409);

        $this->deleteJson("/api/carcass-weight-records/{$again}", ['reason' => 'the new one is wrong'] + $this->signer('d2@test.local', ['delete' => true]))->assertNoContent();
        $this->postJson($url, ['reason' => 'was right'] + $restorer)->assertOk()->assertJsonPath('id', $id);
        $this->assertNull(DB::table('carcass_weight_records')->where('id', $id)->value('deleted_at'));
        $log = DB::table('event_logs')->where('new_value', 'like', '%Restored%')->first();
        $this->assertSame(User::where('email', 'r@test.local')->value('id'), $log->user_id);
        $this->assertStringContainsString('by mistake', $log->new_value);
        $this->postJson($url, ['reason' => 'again'] + $restorer)->assertStatus(422);  // not deleted any more
    }

    // Dec 2026 step 7 — a save made on an older copy is refused (409) with
    // the latest copy; the same save sent again (answer lost) is fine.
    public function test_save_on_an_older_copy_is_refused(): void
    {
        $id = $this->create();
        $this->assertSame(1, $this->getJson("/api/carcass-weight-records/{$id}")->json('version'));

        // PC-A adds HQ1 on version 1 -> version 2.
        $a = $this->body(['right_hind_quarter' => 30, 'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true, 'HQ1' => true], 'version' => 1]);
        $this->putJson("/api/carcass-weight-records/{$id}", $a)->assertOk()->assertJsonPath('version', 2);
        // The same save again (its answer was lost): nothing changes, no 409.
        $this->putJson("/api/carcass-weight-records/{$id}", $a)->assertOk()->assertJsonPath('version', 2);

        // PC-B still has version 1 and changes something else -> refused with the latest copy.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['teeth' => '4', 'version' => 1]))
            ->assertStatus(409)->assertJsonPath('conflict', true)->assertJsonPath('record.version', 2)
            ->assertJsonPath('record.right_hind_quarter', '30.00');
        $this->assertNull(DB::table('carcass_weight_records')->where('id', $id)->value('teeth'));

        // An older app sends no version: still taken (for now) and logged.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['right_hind_quarter' => 30, 'teeth' => '4',
            'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true, 'HQ1' => true]]))->assertOk()->assertJsonPath('version', 3);
        $this->assertStringContainsString('older app', DB::table('event_logs')->where('action', 'Update')->latest('id')->value('new_value'));
    }

    // The 3 Dec case the version stops: a supervisor unlocks a piece, a PC
    // still showing it locked saves -> it must not lock it again.
    public function test_old_copy_cannot_lock_again_a_piece_the_supervisor_unlocked(): void
    {
        $id = $this->create(); // version 1, FQ1+FQ2 locked
        $boss = $this->signer('boss@test.local', ['custom' => ['unlock-locked-weight' => true]]);
        $this->postJson("/api/carcass-weight-records/{$id}/unlock-piece", ['piece' => 'FQ1', 'reason' => 'wrong piece'] + $boss)
            ->assertOk()->assertJsonPath('version', 2);

        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['teeth' => '2', 'version' => 1]))->assertStatus(409);
        $this->assertSame(['FQ2' => true], json_decode(DB::table('carcass_weight_records')->where('id', $id)->value('piece_weight_locks'), true));

        // Approve, delete and restore move the version on as well.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['piece_weight_locks' => ['FQ2' => true], 'in_progress' => false, 'version' => 2]))
            ->assertOk()->assertJsonPath('version', 3);
        $this->postJson("/api/carcass-weight-records/{$id}/approve")->assertOk()->assertJsonPath('version', 4);
    }

    public function test_unlock_needs_the_role_permission_and_a_reason(): void
    {
        $id = $this->create();
        $plain = User::factory()->create([
            'email' => 'op@test.local', 'password' => Hash::make('secret-1'),
            'role_id' => Role::create(['name' => 'Weigher', 'permissions' => ['fullAccess' => false, 'modules' => [
                'carcass-weight' => ['carcass-weight' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => false, 'custom' => ['lock' => true]]],
            ]]])->id,
        ]);
        $boss = User::factory()->create([
            'email' => 'boss@test.local', 'password' => Hash::make('secret-2'),
            'role_id' => Role::create(['name' => 'Supervisor', 'permissions' => ['fullAccess' => false, 'modules' => [
                'carcass-weight' => ['carcass-weight' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => false, 'custom' => ['unlock-locked-weight' => true]]],
            ]]])->id,
        ]);

        $url = "/api/carcass-weight-records/{$id}/unlock-piece";
        $this->postJson($url, ['piece' => 'FQ1', 'reason' => 'wrong animal', 'authorizer_email' => 'op@test.local', 'authorizer_password' => 'secret-1'])->assertForbidden();
        $this->postJson($url, ['piece' => 'FQ1', 'reason' => 'wrong animal', 'authorizer_email' => 'boss@test.local', 'authorizer_password' => 'bad'])->assertStatus(422);
        $this->postJson($url, ['piece' => 'FQ1', 'authorizer_email' => 'boss@test.local', 'authorizer_password' => 'secret-2'])->assertStatus(422);
        $this->postJson($url, ['piece' => 'HQ1', 'reason' => 'x is wrong', 'authorizer_email' => 'boss@test.local', 'authorizer_password' => 'secret-2'])->assertStatus(422);

        $this->postJson($url, ['piece' => 'FQ1', 'reason' => 'wrong animal', 'authorizer_email' => 'boss@test.local', 'authorizer_password' => 'secret-2'])
            ->assertOk()->assertJsonPath('piece_weight_locks', ['FQ2' => true]);

        // Now FQ1 can be weighed again and locked with the new weight.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['right_fore_quarter' => 35.0]))->assertOk();
        $log = DB::table('event_logs')->where('screen', 'Carcass Piece')->where('new_value', 'like', '%Unlocked%')->first();
        $this->assertSame($boss->id, $log->user_id);
        $this->assertStringContainsString('wrong animal', $log->new_value);
        $this->assertStringContainsString('36.4', $log->new_value);
        $this->assertNotNull($plain);
    }

    // Client list 8-12-2026 point 2 — a locked piece's weight is corrected in
    // one step by a role with "Edit Locked Weight"; it stays locked.
    public function test_edit_locked_weight_needs_its_permission_and_moves_the_totals(): void
    {
        $id = $this->create();
        $url = "/api/carcass-weight-records/{$id}/edit-piece";
        $unlocker = $this->signer('unl@test.local', ['custom' => ['unlock-locked-weight' => true]]);
        $editor = $this->signer('edit@test.local', ['custom' => ['edit-locked-weight' => true]]);

        $this->postJson($url, ['piece' => 'FQ1', 'weight' => 35, 'reason' => 'scale slipped'] + $unlocker)->assertForbidden();
        $this->postJson($url, ['piece' => 'FQ1', 'weight' => 35] + $editor)->assertStatus(422);
        $this->postJson($url, ['piece' => 'FQ1', 'weight' => -1, 'reason' => 'below zero'] + $editor)->assertStatus(422);
        $this->postJson($url, ['piece' => 'FQ1', 'weight' => 36.4, 'reason' => 'same weight'] + $editor)->assertStatus(422);

        $this->postJson($url, ['piece' => 'FQ1', 'weight' => 35, 'reason' => 'scale slipped'] + $editor)
            ->assertOk()
            ->assertJsonPath('piece_weight_locks', ['FQ1' => true, 'FQ2' => true])
            ->assertJsonPath('piece_hook_weights.FQ1', 2.3);
        $row = DB::table('carcass_weight_records')->where('id', $id)->first();
        $this->assertEquals(35.0, (float) $row->right_fore_quarter);
        $this->assertEquals(68.9, (float) $row->final_carcass_weight);
        $this->assertEquals(138.6, (float) $row->hanging_weight);

        $log = json_decode(DB::table('event_logs')->where('screen', 'Carcass Piece')->where('new_value', 'like', '%Weight edited%')->value('new_value'), true);
        $this->assertEquals(36.4, $log['old_weight_kg']);
        $this->assertEquals(35, $log['new_weight_kg']);
        $this->assertSame('scale slipped', $log['reason']);

        // Ended slaughter: refused like every other weight change.
        DB::table('slaughter_records')->update(['processing_status' => 'Completed']);
        $this->postJson($url, ['piece' => 'FQ2', 'weight' => 33, 'reason' => 'late fix'] + $editor)
            ->assertStatus(409)->assertJsonPath('slaughter_closed', true);
    }

    // 14 Dec 2026 — the same Edit writes an old piece that was never weighed
    // (not locked): typed by hand, any weight from 0 kg, locked at once.
    public function test_edit_writes_and_locks_an_unweighed_piece_with_any_weight(): void
    {
        $id = $this->create();
        $url = "/api/carcass-weight-records/{$id}/edit-piece";
        $editor = $this->signer('edit@test.local', ['custom' => ['edit-locked-weight' => true]]);
        $plain = $this->signer('plain@test.local', ['custom' => []]);

        $this->postJson($url, ['piece' => 'HQ1', 'weight' => 30.5, 'reason' => 'old animal'] + $plain)->assertForbidden();

        $this->postJson($url, ['piece' => 'HQ1', 'weight' => 30.5, 'reason' => 'old animal, not on the scale'] + $editor)
            ->assertOk()
            ->assertJsonPath('piece_weight_locks.HQ1', true)
            ->assertJsonPath('piece_weight_locks.FQ1', true)
            ->assertJsonPath('piece_hook_weights.HQ1', 2.3);
        $row = DB::table('carcass_weight_records')->where('id', $id)->first();
        $this->assertEquals(30.5, (float) $row->right_hind_quarter);
        $this->assertEquals(100.8, (float) $row->final_carcass_weight);

        // 0 kg is taken (typed on purpose), and a locked piece can go to 0 too.
        $this->postJson($url, ['piece' => 'HQ2', 'weight' => 0, 'reason' => 'no piece'] + $editor)
            ->assertOk()->assertJsonPath('piece_weight_locks.HQ2', true);
        $this->postJson($url, ['piece' => 'FQ2', 'weight' => 0.5, 'reason' => 'mostly bone'] + $editor)->assertOk();
        $this->assertEquals(0.5, (float) DB::table('carcass_weight_records')->where('id', $id)->value('left_fore_quarter'));

        $log = json_decode(DB::table('event_logs')->where('screen', 'Carcass Piece')
            ->where('new_value', 'like', '%entered by hand%')->orderBy('id')->value('new_value'), true);
        $this->assertSame('HQ1', $log['piece']);
        $this->assertTrue($log['typed_by_hand']);
        $this->assertSame('old animal, not on the scale', $log['reason']);

        // An ordinary save afterwards keeps the hand-typed locks.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body([
            'right_hind_quarter' => 30.5, 'left_hind_quarter' => 0, 'left_fore_quarter' => 0.5,
            'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true, 'HQ1' => true, 'HQ2' => true],
            'piece_hook_weights' => ['FQ1' => 2.3, 'FQ2' => 2.3, 'HQ1' => 2.3, 'HQ2' => 2.3],
        ]))->assertOk();
    }

    // 15 Dec 2026 — on the online hub the web may not change weights, except
    // a signed correction (Edit on a piece); it is recorded for the factory.
    public function test_signed_edit_works_on_the_online_hub_and_goes_to_the_factory(): void
    {
        $id = $this->create();
        $editor = $this->signer('edit@test.local', ['custom' => ['edit-locked-weight' => true]]);
        config(['sync.role' => 'hub', 'sync.key' => 'test-key', 'sync.id_offset' => 1]);
        DB::table('sync_outbox')->delete(); // sync: recorded (test)

        // A plain save that changes a weight is still refused on the hub.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['right_hind_quarter' => 30.2]))->assertForbidden();

        $this->postJson("/api/carcass-weight-records/{$id}/edit-piece", ['piece' => 'HQ1', 'weight' => 30.6, 'reason' => 'human error'] + $editor)
            ->assertOk()->assertJsonPath('piece_weight_locks.HQ1', true);
        $this->assertEquals(30.6, (float) DB::table('carcass_weight_records')->where('id', $id)->value('right_hind_quarter'));
        $this->assertDatabaseHas('sync_outbox', ['table_name' => 'carcass_weight_records', 'record_id' => $id]);

        // A web save that sends the same weights back (43 for "43.00") is fine.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body([
            'right_hind_quarter' => '30.6', 'hanging_weight' => 170.6, 'final_carcass_weight' => 100.9,
            'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true, 'HQ1' => true],
            'piece_hook_weights' => ['HQ1' => 2.3, 'FQ1' => 2.3, 'FQ2' => 2.3],
            'comments' => 'checked',
        ]))->assertOk()->assertJsonPath('comments', 'checked');

        // After the correction the guard is on again.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body([
            'right_hind_quarter' => 30.6, 'left_hind_quarter' => 5.5,
            'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true, 'HQ1' => true],
            'piece_hook_weights' => ['FQ1' => 2.3, 'FQ2' => 2.3, 'HQ1' => 2.3],
        ]))->assertForbidden();
    }

    // 15 Dec 2026 — web: an animal missing from an old session is added by
    // hand (signed), with empty pieces, also on the online hub.
    public function test_signed_add_creates_an_empty_animal_on_the_hub(): void
    {
        $editor = $this->signer('edit@test.local', ['custom' => ['edit-locked-weight' => true]]);
        $plain = $this->signer('plain@test.local', ['custom' => []]);
        config(['sync.role' => 'hub', 'sync.key' => 'test-key', 'sync.id_offset' => 1]);
        DB::table('sync_outbox')->delete(); // sync: recorded (test)
        $body = $this->body(['carcass_animal_id' => '30/Cow/Cow/2026-12-02/Naeem/CIS', 'client_uuid' => 'web-30']);

        // A plain add from the web is still refused on the hub.
        $this->postJson('/api/carcass-weight-records', $body)->assertForbidden();
        $this->postJson('/api/carcass-weight-records/signed-add', $body + ['reason' => 'missing animal'] + $plain)->assertForbidden();
        $this->postJson('/api/carcass-weight-records/signed-add', $body + $editor)->assertStatus(422);

        // Weights / locks sent along are ignored: the animal starts empty.
        $id = $this->postJson('/api/carcass-weight-records/signed-add', $body + ['reason' => 'missing animal'] + $editor)
            ->assertCreated()->json('id');
        $row = DB::table('carcass_weight_records')->where('id', $id)->first();
        $this->assertSame('30/Cow/Cow/2026-12-02/Naeem/CIS', $row->carcass_animal_id);
        $this->assertEquals(0, (float) $row->right_fore_quarter);
        $this->assertEquals(0, (float) $row->final_carcass_weight);
        $this->assertNull($row->piece_weight_locks);
        $this->assertDatabaseHas('sync_outbox', ['table_name' => 'carcass_weight_records', 'record_id' => $id]);
        $log = json_decode(DB::table('event_logs')->where('new_value', 'like', '%added by hand%')->value('new_value'), true);
        $this->assertSame('missing animal', $log['reason']);

        // Then each piece is written with Edit.
        $this->postJson("/api/carcass-weight-records/{$id}/edit-piece", ['piece' => 'FQ1', 'weight' => 41.2, 'reason' => 'typed'] + $editor)
            ->assertOk()->assertJsonPath('piece_weight_locks.FQ1', true);

        // Same serial again: refused, no second record.
        $this->postJson('/api/carcass-weight-records/signed-add', array_replace($body, ['client_uuid' => 'web-30b']) + ['reason' => 'again'] + $editor)
            ->assertStatus(409);
    }

    // Client list 8-12-2026 point 7 — an offal row goes to a buyer or back to
    // its own supplier (no buyer); both are kept on the Slaughter ID.
    public function test_offal_can_go_back_to_the_supplier(): void
    {
        $supplier = DB::table('suppliers')->insertGetId(array_merge(array_fill_keys([
            'supplier_code', 'supplier_type', 'company_name', 'supplier_name', 'contact_person', 'cnic_or_registration_no',
            'mobile', 'email', 'address', 'city', 'country', 'payment_terms', 'currency',
        ], 'x'), ['supplier_type' => 'Individual Farmer', 'created_at' => now(), 'updated_at' => now()]));
        $buyer = DB::table('offal_collectors')->insertGetId(['name' => 'Buyer A', 'created_at' => now(), 'updated_at' => now()]);

        $this->putJson("/api/slaughter-records/{$this->slaughterId}", ['offal_entries' => [
            ['supplier_id' => $supplier, 'pieces' => 6, 'offal_collector_id' => $buyer, 'comments' => null],
            ['supplier_id' => $supplier, 'pieces' => 4, 'offal_collector_id' => null, 'comments' => 'own use', 'returned_to_supplier' => true],
        ]])->assertOk()
            ->assertJsonPath('offal_entries.0.offal_collector_id', $buyer)
            ->assertJsonPath('offal_entries.1.returned_to_supplier', true)
            ->assertJsonPath('offal_entries.1.offal_collector_id', null);
    }

    // Client list 8-12-2026 point 8 — Reject a locked piece, trim it with
    // Minus (accepted again, cut-off part is not rejection), undo a mistake.
    public function test_reject_minus_and_undo_a_piece(): void
    {
        $id = $this->create();
        $base = "/api/carcass-weight-records/{$id}";
        $rejections = fn () => json_decode((string) DB::table('carcass_weight_records')->where('id', $id)->value('piece_rejections'), true);

        // Only a locked piece; not twice.
        $this->postJson("{$base}/reject-piece", ['piece' => 'HQ1'])->assertStatus(422);
        $this->postJson("{$base}/reject-piece", ['piece' => 'FQ1'])->assertOk()->assertJsonPath('piece_rejections.FQ1.status', 'rejected');
        $this->postJson("{$base}/reject-piece", ['piece' => 'FQ1'])->assertStatus(422);

        // An ordinary save (older copy of the screen) does not undo it.
        $version = (int) DB::table('carcass_weight_records')->where('id', $id)->value('version');
        $this->putJson($base, $this->body(['version' => $version, 'piece_rejections' => null]))->assertOk();
        $this->assertSame('rejected', $rejections()['FQ1']['status']);

        // Minus: only on a rejected piece, only smaller, at least 2 kg left.
        $this->postJson("{$base}/minus-piece", ['piece' => 'FQ2', 'minus' => 1])->assertStatus(422);
        $this->postJson("{$base}/minus-piece", ['piece' => 'FQ1', 'minus' => -3])->assertStatus(422);
        $this->postJson("{$base}/minus-piece", ['piece' => 'FQ1', 'minus' => 35])->assertStatus(422);
        $this->postJson("{$base}/minus-piece", ['piece' => 'FQ1', 'minus' => 5.9])->assertOk()
            ->assertJsonPath('piece_rejections.FQ1.status', 'reweighed')
            ->assertJsonPath('piece_weight_locks.FQ1', true);
        $row = DB::table('carcass_weight_records')->where('id', $id)->first();
        $this->assertEquals(30.5, (float) $row->right_fore_quarter);
        $this->assertEquals(64.4, (float) $row->final_carcass_weight);
        $this->assertEquals(5.9, $rejections()['FQ1']['minus_kg']);
        $this->assertEquals(36.4, $rejections()['FQ1']['original_kg']);

        // Undo needs the permission + password + reason (by someone allowed).
        $this->postJson("{$base}/reject-piece", ['piece' => 'FQ2'])->assertOk();
        $plain = $this->signer('op@test.local', ['custom' => ['lock' => true]]);
        $boss = $this->signer('boss@test.local', ['custom' => ['reject-piece' => true]]);
        $this->postJson("{$base}/undo-reject", ['piece' => 'FQ2', 'reason' => 'wrong piece'] + $plain)->assertForbidden();
        $this->postJson("{$base}/undo-reject", ['piece' => 'FQ2'] + $boss)->assertStatus(422);
        $this->postJson("{$base}/undo-reject", ['piece' => 'FQ2', 'reason' => 'wrong piece'] + $boss)->assertOk();
        $this->assertArrayNotHasKey('FQ2', $rejections());

        $events = DB::table('event_logs')->where('screen', 'Carcass Piece')->pluck('new_value')
            ->map(fn ($v) => json_decode($v, true)['event'])->all();
        $this->assertContains('Rejected', $events);
        $this->assertContains('Reweighed (Minus)', $events);
        $this->assertContains('Rejection undone', $events);

        // A role without "Reject Piece" cannot reject.
        $weigher = User::factory()->create(['role_id' => Role::create(['name' => 'Weigher', 'permissions' => ['fullAccess' => false, 'modules' => [
            'carcass-weight' => ['carcass-weight' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => false, 'custom' => ['lock' => true]]],
        ]]])->id]);
        Sanctum::actingAs($weigher);
        $this->postJson("{$base}/reject-piece", ['piece' => 'FQ2'])->assertForbidden();

        // Ended slaughter: refused.
        Sanctum::actingAs(User::factory()->create());
        DB::table('slaughter_records')->update(['processing_status' => 'Completed']);
        $this->postJson("{$base}/reject-piece", ['piece' => 'FQ2'])->assertStatus(409);
    }

    // Client list 8-12-2026 point 9 — a piece is rejected in one place only.
    public function test_a_piece_is_never_rejected_on_both_screens(): void
    {
        $id = $this->create();
        $base = "/api/carcass-weight-records/{$id}";
        $slaughter = "/api/slaughter-records/{$this->slaughterId}";

        // Rejected on End Slaughter (Tag ID) → refused on the carcass screen.
        $this->putJson($slaughter, ['rejected_piece_ids' => ['61/FQ2/Cow/Cow/2026-12-03/Naeem/CIS']])->assertOk();
        $this->postJson("{$base}/reject-piece", ['piece' => 'FQ2'])->assertStatus(422)
            ->assertJsonFragment(['Piece 61/FQ2 is already rejected on the End Slaughter screen — it cannot be rejected twice.']);

        // Rejected on the carcass screen → refused on End Slaughter (also after Minus).
        $this->postJson("{$base}/reject-piece", ['piece' => 'FQ1'])->assertOk();
        $this->putJson($slaughter, ['rejected_piece_ids' => ['61/FQ2/x', '61/FQ1/x']])->assertStatus(422)
            ->assertJsonValidationErrors('rejected_piece_ids');
        $this->postJson("{$base}/minus-piece", ['piece' => 'FQ1', 'minus' => 2])->assertOk();
        $this->putJson($slaughter, ['rejected_piece_ids' => ['61/FQ1/x']])->assertStatus(422);
        $this->assertSame(['61/FQ2/Cow/Cow/2026-12-03/Naeem/CIS'], json_decode((string) DB::table('slaughter_records')->value('rejected_piece_ids'), true));

        // Other pieces are still free to reject on End Slaughter.
        $this->putJson($slaughter, ['rejected_piece_ids' => ['61/FQ2/x', '62/FQ1/x']])->assertOk();
    }

    private function customer(string $name): int
    {
        return DB::table('customers')->insertGetId(array_merge(array_fill_keys([
            'company_name', 'customer_name', 'contact_person', 'email', 'mobile', 'industry_type', 'customer_category',
            'currency', 'payment_terms', 'billing_address', 'shipping_address', 'country', 'city',
        ], 'x'), ['customer_code' => 'C-'.$name, 'customer_type' => 'Local', 'customer_name' => $name, 'created_at' => now(), 'updated_at' => now()]));
    }

    // Client list 8-12-2026 points 12-13 — a re-weighed piece can be sold to
    // another customer / commercial agent at End Slaughter.
    public function test_a_reweighed_piece_can_be_sold_to_another_customer(): void
    {
        $first = $this->customer('First');
        $buyer = $this->customer('Buyer');
        $id = $this->create(['customer_id' => $first]);
        $base = "/api/carcass-weight-records/{$id}";
        $slaughter = "/api/slaughter-records/{$this->slaughterId}";
        $row = fn () => DB::table('carcass_weight_records')->where('id', $id)->first();
        $json = fn ($v) => json_decode((string) $v, true);

        // Only a re-weighed piece: FQ1 is just locked → refused.
        $this->putJson($slaughter, ['piece_sales' => [['tag_id' => '61/FQ1/x', 'customer_id' => $buyer]]])
            ->assertStatus(422)->assertJsonValidationErrors('piece_sales');
        $this->putJson($slaughter, ['piece_sales' => [['tag_id' => '99/FQ1/x', 'customer_id' => $buyer]]])->assertStatus(422);

        // Re-weighed on the carcass screen (Reject + Minus) → sold to Buyer, agent Ali.
        $this->postJson("{$base}/reject-piece", ['piece' => 'FQ1'])->assertOk();
        $this->postJson("{$base}/minus-piece", ['piece' => 'FQ1', 'minus' => 2])->assertOk();
        $this->putJson($slaughter, ['piece_sales' => [['tag_id' => '61/FQ1/x', 'customer_id' => $buyer, 'agent' => 'Ali']]])->assertOk();
        $this->assertEquals($buyer, $json($row()->piece_customers)['FQ1']);
        $this->assertSame(['customer_id' => $buyer, 'agent' => 'Ali', 'from_customer_id' => $first],
            array_intersect_key($json($row()->piece_sales)['FQ1'], array_flip(['customer_id', 'agent', 'from_customer_id'])));
        $this->assertArrayNotHasKey('FQ2', (array) $json($row()->piece_customers)); // other piece untouched

        // An ordinary save (a Slaughter edit clearing piece customers) cannot take it back.
        $version = (int) $row()->version;
        $this->putJson($base, $this->body(['version' => $version, 'customer_id' => $first, 'piece_customers' => null, 'right_fore_quarter' => 34.4, 'final_carcass_weight' => 68.3, 'hanging_weight' => 138]))->assertOk();
        $this->assertEquals($buyer, $json($row()->piece_customers)['FQ1']);

        // Re-weighed on End Slaughter (sent in the same save) → allowed; no customer = keeps its own.
        $this->putJson($slaughter, [
            'rejected_piece_ids' => ['61/FQ2/x'],
            're_weight_entries' => [['tag_id' => '61/FQ2/x', 'original_weight' => 33.9, 'new_weight' => 30]],
            'piece_sales' => [['tag_id' => '61/FQ2/x', 'customer_id' => null, 'agent' => 'Bilal']],
        ])->assertOk();
        $this->assertEquals($first, $json($row()->piece_customers)['FQ2']);
        $this->assertSame('Bilal', $json($row()->piece_sales)['FQ2']['agent']);

        // Back to its first customer with no agent: the sale is gone.
        $this->putJson($slaughter, ['piece_sales' => [['tag_id' => '61/FQ1/x', 'customer_id' => $first, 'agent' => null]]])->assertOk();
        $this->assertArrayNotHasKey('FQ1', $json($row()->piece_sales));
        $this->assertEquals($first, $json($row()->piece_customers)['FQ1']);

        $events = DB::table('event_logs')->where('screen', 'Carcass Piece')->pluck('new_value')
            ->map(fn ($v) => json_decode($v, true)['event'])->all();
        $this->assertContains('Sold (re-weighed piece)', $events);

        // Ended slaughter: refused.
        DB::table('slaughter_records')->update(['processing_status' => 'Completed']);
        $this->putJson($slaughter, ['piece_sales' => [['tag_id' => '61/FQ2/x', 'customer_id' => $buyer]]])->assertStatus(422);
    }

    public function test_every_lock_is_written_to_the_piece_history(): void
    {
        $id = $this->create();
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['right_hind_quarter' => 30.2, 'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true, 'HQ1' => true]]))->assertOk();
        $pieces = DB::table('event_logs')->where('screen', 'Carcass Piece')->pluck('new_value')->map(fn ($v) => json_decode($v, true)['piece'])->all();
        $this->assertSame(['FQ1', 'FQ2', 'HQ1'], $pieces);
        $create = json_decode(DB::table('event_logs')->where('action', 'Create')->value('new_value'), true);
        $this->assertEquals(36.4, $create['right_fore_quarter']);
        $update = json_decode(DB::table('event_logs')->where('screen', 'Carcass Weight')->where('action', 'Update')->value('new_value'), true);
        $this->assertEquals(0, $update['before']['right_hind_quarter']);
    }

    // Dec 2026 step 6 — End Slaughter only when the checklist passes, checked
    // by the server too (an older app or a stale copy cannot skip it).
    public function test_end_slaughter_refused_until_the_checklist_passes(): void
    {
        $end = fn () => $this->putJson("/api/slaughter-records/{$this->slaughterId}", ['processing_status' => 'Completed']);

        // Nothing weighed yet.
        $this->getJson("/api/slaughter-records/{$this->slaughterId}/close-check")->assertOk()
            ->assertJsonPath('ok', false)->assertJsonPath('animals', 0)
            ->assertJsonPath('checks.0.key', 'weighed')->assertJsonPath('checks.0.ok', false);
        $end()->assertStatus(422);

        // Animal 61: still open, HQ1/HQ2 unlocked, Pending.
        $a = $this->create();
        $check = $this->getJson("/api/slaughter-records/{$this->slaughterId}/close-check")->assertOk()->json();
        $byKey = collect($check['checks'])->keyBy('key');
        $this->assertFalse($check['ok']);
        $this->assertSame(['Animal 61 is still open in a weighing session (not saved with Save).'], $byKey['finished']['problems']);
        $this->assertSame(['Animal 61: HQ1, HQ2 not locked.'], $byKey['locked']['problems']);
        $this->assertSame(['Animal 61 is Pending.'], $byKey['approved']['problems']);
        $this->assertTrue($byKey['min_weight']['ok']);
        $this->assertTrue($byKey['duplicates']['ok']);
        $end()->assertStatus(422)->assertJsonFragment(['Every piece of every animal locked: Animal 61: HQ1, HQ2 not locked.']);
        $this->assertSame('In Progress', DB::table('slaughter_records')->value('processing_status'));

        // An old 0 kg lock and a double (written straight in, as old data was).
        DB::table('carcass_weight_records')->insert([
            'slaughter_record_id' => $this->slaughterId, 'carcass_animal_id' => '61/Cow', 'hanging_weight' => 0,
            'weight_date_time' => now(), 'scale_id' => 'N/A', 'right_fore_quarter' => 0, 'left_fore_quarter' => 0,
            'right_hind_quarter' => 0, 'left_hind_quarter' => 0, 'final_carcass_weight' => 0, 'manual_override' => 1,
            'supervisor_approval' => 'Approved', 'cut_type' => 'Dual',
            'piece_weight_locks' => json_encode(['FQ' => true, 'HQ' => true]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $byKey = collect($this->getJson("/api/slaughter-records/{$this->slaughterId}/close-check")->json('checks'))->keyBy('key');
        $this->assertSame(['Animal 61: FQ is 0.00 kg.', 'Animal 61: HQ is 0.00 kg.'], $byKey['min_weight']['problems']);
        $this->assertStringStartsWith('Animal 61 has 2 records', $byKey['duplicates']['problems'][0]);
        DB::table('carcass_weight_records')->where('cut_type', 'Dual')->delete();

        // Finished properly: every piece locked, saved, approved -> it ends.
        $this->putJson("/api/carcass-weight-records/{$a}", $this->body([
            'right_hind_quarter' => 35.0, 'left_hind_quarter' => 80.0, 'in_progress' => false,
            'piece_weight_locks' => ['FQ1' => true, 'FQ2' => true, 'HQ1' => true, 'HQ2' => true],
        ]))->assertOk();
        $this->postJson("/api/carcass-weight-records/{$a}/approve")->assertOk();
        $check = $this->getJson("/api/slaughter-records/{$this->slaughterId}/close-check")->json();
        $this->assertTrue($check['ok']);
        // 80 kg next to ~35 kg pieces: a warning only.
        $odd = collect($check['checks'])->firstWhere('key', 'odd_weight');
        $this->assertSame('warn', $odd['level']);
        $this->assertSame(['Animal 61: HQ2 is 80.00 kg — its other pieces average 35.10 kg.'], $odd['problems']);
        $end()->assertOk()->assertJsonPath('processing_status', 'Completed');
    }

    public function test_an_ended_slaughter_keeps_its_weights_until_reopened(): void
    {
        $a = $this->create(['in_progress' => false]);
        DB::table('slaughter_records')->update(['processing_status' => 'Completed']);
        $closed = fn ($r) => $r->assertStatus(409)->assertJsonPath('slaughter_closed', true);
        $version = fn () => (int) DB::table('carcass_weight_records')->where('id', $a)->value('version');

        // Weights, locks, new animals, delete, restore, unlock: all refused.
        $closed($this->putJson("/api/carcass-weight-records/{$a}", $this->body(['right_hind_quarter' => 30, 'in_progress' => false, 'version' => $version()])));
        $closed($this->postJson('/api/carcass-weight-records', $this->body(['carcass_animal_id' => '62/Cow', 'client_uuid' => 'row-62'])));
        $deleter = $this->signer('del@test.local', ['delete' => true]);
        $closed($this->deleteJson("/api/carcass-weight-records/{$a}", ['reason' => 'test'] + $deleter));
        $unlocker = $this->signer('unl@test.local', ['custom' => ['unlock-locked-weight' => true]]);
        $closed($this->postJson("/api/carcass-weight-records/{$a}/unlock-piece", ['piece' => 'FQ1', 'reason' => 'test'] + $unlocker));
        $this->assertSame(1, $this->rows());
        $this->assertEquals(0, (float) DB::table('carcass_weight_records')->value('right_hind_quarter'));

        // Chiller / transfer fields still change (Cold Storage, Meat Transfer).
        $this->putJson("/api/carcass-weight-records/{$a}", $this->body([
            'in_progress' => false, 'version' => $version(), 'piece_chillers' => ['FQ1' => 'Chiller 1'],
        ]))->assertOk()->assertJsonPath('piece_chillers.FQ1', 'Chiller 1');

        // A save on an old copy of the slaughter cannot open it again.
        $this->putJson("/api/slaughter-records/{$this->slaughterId}", ['processing_status' => 'In Progress', 'remarks' => 'x'])->assertOk()
            ->assertJsonPath('processing_status', 'Completed')->assertJsonPath('remarks', 'x');

        // Reopen (password) -> weights can change again.
        $opener = User::factory()->create(['email' => 'boss@test.local', 'password' => Hash::make('pw-boss')]);
        $this->postJson("/api/slaughter-records/{$this->slaughterId}/reopen", ['authorizer_email' => $opener->email, 'authorizer_password' => 'pw-boss'])->assertOk();
        $this->putJson("/api/carcass-weight-records/{$a}", $this->body(['right_hind_quarter' => 30, 'in_progress' => false, 'version' => $version()]))->assertOk();
    }

    // Dec 2026 plan step 2 — read-only list of old bad data, with the
    // duplicate to keep suggested; only for Data Check's View permission.
    // Client list 8-12-2026 point 25 — optional Reference No + Comments per animal.
    public function test_reference_no_and_comments_are_optional_and_kept(): void
    {
        $id = $this->create(); // without them
        $this->assertNull(DB::table('carcass_weight_records')->where('id', $id)->value('reference_no'));

        $row = fn () => DB::table('carcass_weight_records')->where('id', $id)->first(['reference_no', 'comments']);
        $version = fn () => (int) DB::table('carcass_weight_records')->where('id', $id)->value('version');
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['reference_no' => 'REF-77', 'comments' => 'Truck 4, late arrival', 'version' => $version()]))
            ->assertOk()->assertJsonPath('reference_no', 'REF-77')->assertJsonPath('comments', 'Truck 4, late arrival');

        // An older app (1.0.3) does not send them: they stay.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['version' => $version()]))->assertOk();
        $this->assertSame(['REF-77', 'Truck 4, late arrival'], array_values((array) $row()));

        // Too long is refused.
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['reference_no' => str_repeat('x', 101), 'version' => $version()]))
            ->assertStatus(422)->assertJsonValidationErrors('reference_no');
        $this->putJson("/api/carcass-weight-records/{$id}", $this->body(['comments' => str_repeat('x', 1001), 'version' => $version()]))
            ->assertStatus(422)->assertJsonValidationErrors('comments');
    }

    // Client list 8-12-2026 point 29 — "Approve all" in one request.
    public function test_approve_many_in_one_request(): void
    {
        $raw = fn (string $animal, array $over = []) => DB::table('carcass_weight_records')->insertGetId(array_replace([
            'slaughter_record_id' => $this->slaughterId, 'carcass_animal_id' => $animal, 'weight_date_time' => now(), 'scale_id' => 'N/A',
            'right_fore_quarter' => 40, 'left_fore_quarter' => 41, 'right_hind_quarter' => 0, 'left_hind_quarter' => 0,
            'hanging_weight' => 85.6, 'final_carcass_weight' => 81, 'hook_weight' => 2.3, 'manual_override' => 1,
            'supervisor_approval' => 'Pending', 'cut_type' => 'Quarter', 'version' => 3, 'created_at' => now(), 'updated_at' => now(),
        ], $over));
        $a = $raw('80/Cow');
        $b = $raw('81/Cow');
        $weighing = $raw('82/Cow', ['in_progress' => 1]);
        $done = $raw('83/Cow', ['supervisor_approval' => 'Approved']);

        // A role without Approve is refused (here and on the one-animal approve).
        $noApprove = Role::create(['name' => 'No approve', 'permissions' => ['fullAccess' => false, 'modules' => [
            'carcass-weight' => ['carcass-weight' => ['view' => true, 'add' => true, 'edit' => true, 'delete' => false, 'custom' => ['lock' => true]]],
        ]]]);
        Sanctum::actingAs(User::factory()->create(['role_id' => $noApprove->id]));
        $this->postJson('/api/carcass-weight-records/approve-many', ['ids' => [$a]])->assertForbidden();
        $this->postJson("/api/carcass-weight-records/{$a}/approve")->assertForbidden();

        $approver = Role::create(['name' => 'Approver', 'permissions' => ['fullAccess' => false, 'modules' => [
            'carcass-weight' => ['carcass-weight' => ['view' => true, 'add' => false, 'edit' => false, 'delete' => false, 'custom' => ['approve' => true]]],
        ]]]);
        Sanctum::actingAs(User::factory()->create(['role_id' => $approver->id]));
        $res = $this->postJson('/api/carcass-weight-records/approve-many', ['ids' => [$a, $b, $weighing, $done]])->assertOk();
        $this->assertSame([['id' => $a, 'version' => 4], ['id' => $b, 'version' => 4]], $res->json('approved'));
        $this->assertSame([$weighing, $done], collect($res->json('skipped'))->pluck('id')->all());
        $this->assertSame(['Approved', 'Approved', 'Pending', 'Approved'],
            DB::table('carcass_weight_records')->whereIn('id', [$a, $b, $weighing, $done])->orderBy('id')->pluck('supervisor_approval')->all());
        $this->assertSame(2, DB::table('event_logs')->where('action', 'Approve')->count());

        // Sent again: nothing approved twice.
        $this->assertSame([], $this->postJson('/api/carcass-weight-records/approve-many', ['ids' => [$a, $b]])->assertOk()->json('approved'));
        $this->assertSame(2, DB::table('event_logs')->where('action', 'Approve')->count());
    }

    // Client list 8-12-2026 points 17/21 — never locked with Hook Weight 0.
    public function test_a_piece_cannot_be_locked_with_hook_zero(): void
    {
        $this->postJson('/api/carcass-weight-records', $this->body(['hook_weight' => 0, 'piece_hook_weights' => null]))
            ->assertStatus(422)->assertJsonValidationErrors('piece_weight_locks');
        $this->postJson('/api/carcass-weight-records', $this->body(['hook_weight' => 0, 'piece_hook_weights' => ['FQ1' => 0, 'FQ2' => 2.3]]))
            ->assertStatus(422);
        $this->create(); // hook 2.3: fine
    }

    // Points 17/21 — old animals saved with the hook still in the weight:
    // listed by Data Check, and the hook taken off once, with a password.
    public function test_data_check_takes_the_hook_off_old_animals(): void
    {
        $raw = fn (array $over) => DB::table('carcass_weight_records')->insertGetId(array_replace([
            'slaughter_record_id' => $this->slaughterId, 'carcass_animal_id' => '70/Cow', 'weight_date_time' => now(), 'scale_id' => 'N/A',
            'right_fore_quarter' => 40, 'left_fore_quarter' => 41, 'right_hind_quarter' => 42, 'left_hind_quarter' => 43,
            'hanging_weight' => 166, 'final_carcass_weight' => 166, 'hook_weight' => 0, 'manual_override' => 1,
            'supervisor_approval' => 'Approved', 'cut_type' => 'Quarter', 'piece_weight_locks' => json_encode(['FQ1' => true, 'FQ2' => true, 'HQ1' => true, 'HQ2' => true]),
            'created_at' => now(), 'updated_at' => now(),
        ], $over));
        $withHook = $raw([]);
        $hookChangedLater = $raw(['carcass_animal_id' => '71/Cow', 'hook_weight' => 2.3]);
        $correct = $raw(['carcass_animal_id' => '72/Cow', 'hook_weight' => 2.3, 'hanging_weight' => 175.2]);
        $tiny = $raw(['carcass_animal_id' => '73/Cow', 'left_hind_quarter' => 4, 'hanging_weight' => 127, 'final_carcass_weight' => 127]);
        DB::table('slaughter_records')->update(['processing_status' => 'Completed']);

        $listed = collect($this->getJson('/api/carcass-weight-records/data-check')->assertOk()->json('problems'))
            ->where('type', 'hook_not_taken');
        $this->assertSame([$withHook, $hookChangedLater, $tiny], $listed->pluck('record_id')->sort()->values()->all());
        $this->assertSame(4, $listed->firstWhere('record_id', $withHook)['pieces']);

        $plain = $this->signer('plain@test.local', ['custom' => ['lock' => true]]);
        $boss = $this->signer('boss2@test.local', ['custom' => ['edit-locked-weight' => true]]);
        $fix = fn (array $ids, array $who, array $extra = []) => $this->postJson('/api/carcass-weight-records/hook-fix',
            ['ids' => $ids, 'hook' => 2.3, 'reason' => 'weighed with hook 0'] + $extra + $who);
        $fix([$withHook], $plain)->assertForbidden();
        $this->postJson('/api/carcass-weight-records/hook-fix', ['ids' => [$withHook], 'hook' => 0, 'reason' => 'x x x'] + $boss)->assertStatus(422);

        $res = $fix([$withHook, $hookChangedLater, $correct, $tiny], $boss)->assertOk();
        $this->assertSame([$withHook, $hookChangedLater], $res->json('fixed'));
        $this->assertSame([$correct, $tiny], collect($res->json('skipped'))->pluck('id')->all());

        $row = DB::table('carcass_weight_records')->where('id', $withHook)->first();
        $this->assertEquals([37.7, 38.7, 39.7, 40.7, 156.8, 166.0, 2.3],
            [(float) $row->right_fore_quarter, (float) $row->left_fore_quarter, (float) $row->right_hind_quarter,
                (float) $row->left_hind_quarter, (float) $row->final_carcass_weight, (float) $row->hanging_weight, (float) $row->hook_weight]);
        $this->assertEquals(2.3, json_decode($row->piece_hook_weights, true)['HQ2']);

        // Never twice.
        $this->assertSame([], $fix([$withHook], $boss)->assertOk()->json('fixed'));
        $this->assertEquals(156.8, (float) DB::table('carcass_weight_records')->where('id', $withHook)->value('final_carcass_weight'));
        $this->assertSame(2, DB::table('event_logs')->where('new_value', 'like', '%Hook taken off (Data Check)%')->count());
    }

    public function test_data_check_lists_old_problems_without_changing_anything(): void
    {
        $raw = fn (array $over) => DB::table('carcass_weight_records')->insertGetId(array_replace([
            'slaughter_record_id' => $this->slaughterId, 'carcass_animal_id' => '61/Cow', 'hanging_weight' => 0,
            'weight_date_time' => now(), 'scale_id' => 'N/A', 'right_fore_quarter' => 0, 'left_fore_quarter' => 0,
            'right_hind_quarter' => 0, 'left_hind_quarter' => 0, 'final_carcass_weight' => 0, 'manual_override' => 1,
            'supervisor_approval' => 'Approved', 'cut_type' => 'Quarter', 'created_at' => now(), 'updated_at' => now(),
        ], $over));
        $full = ['FQ1' => true, 'FQ2' => true, 'HQ1' => true, 'HQ2' => true];
        // Animal 61 three times (4 Dec): FQ1 only, the full one, an empty one.
        $part = $raw(['right_fore_quarter' => 38.2, 'piece_weight_locks' => json_encode(['FQ1' => true])]);
        $best = $raw(['right_fore_quarter' => 38.2, 'left_fore_quarter' => 36, 'right_hind_quarter' => 40, 'left_hind_quarter' => 41, 'piece_weight_locks' => json_encode($full)]);
        $empty = $raw([]);
        // Animal 110: a hind quarter locked at 0 kg.
        $light = $raw(['carcass_animal_id' => '110/Cow', 'right_fore_quarter' => 30, 'left_fore_quarter' => 31, 'right_hind_quarter' => 33, 'left_hind_quarter' => 0, 'piece_weight_locks' => json_encode($full)]);
        DB::table('slaughter_records')->update(['processing_status' => 'Completed']);
        $before = DB::table('carcass_weight_records')->orderBy('id')->get()->toJson();

        $res = $this->getJson('/api/carcass-weight-records/data-check')->assertOk();
        $this->assertSame(4, $res->json('records'));
        $p = collect($res->json('problems'));
        $dups = $p->where('type', 'duplicate')->keyBy('record_id');
        $this->assertSame([$part, $best, $empty], $dups->keys()->sort()->values()->all());
        $this->assertSame('keep', $dups[$best]['suggest']);
        $this->assertSame('delete', $dups[$part]['suggest']);
        $this->assertSame('delete', $dups[$empty]['suggest']);
        $this->assertStringStartsWith('Suggested to KEEP — animal 61 has 3 records', $dups[$best]['detail']);
        $this->assertSame('SLT-T-1', 'SLT-'.$dups[$best]['slaughter_code']);
        $lightRow = $p->firstWhere('type', 'light_locked');
        $this->assertSame([$light, 'HQ2'], [$lightRow['record_id'], $lightRow['piece']]);
        $this->assertSame([$empty], $p->where('type', 'empty_record')->pluck('record_id')->all());
        $this->assertSame([$part], $p->where('type', 'unlocked_ended')->pluck('record_id')->all());
        $this->assertSame($before, DB::table('carcass_weight_records')->orderBy('id')->get()->toJson());

        // Cleanup from Data Check on this ended slaughter: duplicates/empty
        // only, never the one suggested to keep or any other animal.
        $deleter = $this->signer('del@test.local', ['delete' => true]);
        $wipe = fn (array $ids) => $this->postJson('/api/carcass-weight-records/bulk-delete', ['ids' => $ids, 'reason' => 'duplicate', 'data_check' => true] + $deleter);
        $wipe([$best])->assertStatus(409);
        $wipe([$light])->assertStatus(409);
        $wipe([$part, $empty])->assertOk()->assertJsonPath('deleted', [$part, $empty]);
        $this->postJson('/api/carcass-weight-records/bulk-delete', ['ids' => [$light], 'reason' => 'x1x'] + $deleter)->assertStatus(409);
        $this->assertStringContainsString('old-data cleanup from Data Check', DB::table('event_logs')->where('action', 'Delete')->value('new_value'));
        // Deleted by mistake -> restore works on the ended slaughter.
        $restorer = $this->signer('res@test.local', ['custom' => ['restore-deleted-weight' => true]]);
        $this->postJson("/api/carcass-weight-records/{$part}/restore", ['reason' => 'mistake'] + $restorer)->assertStatus(409); // 61 is still there ($best)
        $this->postJson("/api/carcass-weight-records/{$empty}/restore", ['reason' => 'mistake'] + $restorer)->assertStatus(409);
        // After the cleanup no duplicate is left; animal 110's 0 kg piece still is.
        $after = collect($this->getJson('/api/carcass-weight-records/data-check')->json('problems'));
        $this->assertSame([], $after->where('type', 'duplicate')->all());
        $this->assertSame(['110'], $after->pluck('serial')->unique()->values()->all());

        // A role without Data Check cannot open it.
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::create(['name' => 'Plain', 'permissions' => ['fullAccess' => false, 'modules' => []]])->id]));
        $this->getJson('/api/carcass-weight-records/data-check')->assertForbidden();
    }

    public function test_server_settings_check_on_the_login_screen(): void
    {
        $this->app['auth']->forgetGuards();
        User::factory()->create(['email' => 'admin@test.local', 'password' => Hash::make('pw-123'), 'role_id' => null]);
        User::factory()->create([
            'email' => 'clerk@test.local', 'password' => Hash::make('pw-456'),
            'role_id' => Role::create(['name' => 'Clerk', 'permissions' => ['fullAccess' => false, 'modules' => []]])->id,
        ]);
        $this->postJson('/api/server-settings/check', ['email' => 'admin@test.local', 'password' => 'pw-123'])->assertOk()->assertJsonPath('ok', true);
        $this->postJson('/api/server-settings/check', ['email' => 'admin@test.local', 'password' => 'nope'])->assertStatus(422);
        $this->postJson('/api/server-settings/check', ['email' => 'clerk@test.local', 'password' => 'pw-456'])->assertForbidden();
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }
}
