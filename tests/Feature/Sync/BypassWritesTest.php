<?php

namespace Tests\Feature\Sync;

use App\Models\CaptureEvidence;
use App\Models\CarcassWeightRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BypassWritesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sync.role' => 'source']);
        $this->user = User::factory()->create(['email' => 'auth@example.test', 'password' => 'pw-test-123']);
        Sanctum::actingAs($this->user);
    }

    /** Fixture rows go in with the query builder (no outbox line) and FK checks off. */
    private function fixture(string $table, array $row): int
    {
        Schema::disableForeignKeyConstraints();
        $id = DB::table($table)->insertGetId($row + ['created_at' => now(), 'updated_at' => now()]);
        Schema::enableForeignKeyConstraints();

        return $id;
    }

    private function lines(string $table)
    {
        return DB::table('sync_outbox')->where('table_name', $table)->orderBy('id')->get();
    }

    private function slaughter(string $code, int $seq): int
    {
        return $this->fixture('slaughter_records', [
            'animal_code' => $code, 'animal_sequence_number' => $seq, 'slaughter_date' => '2026-11-18',
            'slaughter_operator' => 'op', 'processing_status' => 'In Progress',
        ]);
    }

    public function test_slaughter_merge_records_moved_child_rows(): void
    {
        $from = $this->slaughter('SL-A', 1);
        $into = $this->slaughter('SL-B', 2);
        $offal = $this->fixture('offal_recoveries', [
            'recovery_number' => 'OR-1', 'slaughter_record_id' => $from, 'recovery_date' => '2026-11-18',
            'recovery_type' => 'Offal', 'measured_weight' => 5, 'recorded_by' => 'op',
        ]);

        $this->postJson("/api/slaughter-records/{$from}/merge", [
            'authorizer_email' => 'auth@example.test', 'authorizer_password' => 'pw-test-123',
            'into_slaughter_record_id' => $into, 'records' => [],
        ])->assertSuccessful();

        $line = $this->lines('offal_recoveries')->last();
        $this->assertNotNull($line);
        $this->assertEquals($offal, $line->record_id);
        $this->assertEquals($into, json_decode($line->payload, true)['slaughter_record_id']);
        $this->assertSame('delete', $this->lines('slaughter_records')->last()->operation);
    }

    public function test_storage_session_create_records_unit_occupancy(): void
    {
        $unit = $this->fixture('storage_units', ['name' => 'Chiller 1', 'type' => 'Chiller', 'capacity_kg' => 1000, 'occupied_kg' => 0]);
        $lot = $this->fixture('lots', [
            'lot_code' => 'LOT-1', 'supplier_id' => 1, 'grn_id' => 1, 'livestock_type' => 'Cattle', 'number_of_animals' => 1,
            'total_live_weight' => 100, 'allocation_date' => '2026-11-18', 'created_by' => 'op', 'supplier_committed_weight' => 100,
        ]);

        $this->postJson('/api/storage-sessions', [
            'storage_unit_id' => $unit, 'lot_id' => $lot, 'product_weight' => 250, 'time_in' => '2026-11-18 10:00:00', 'status' => 'Active',
        ])->assertCreated();

        // the unit's kg travels as a +250 delta, so both sides' changes add up
        $line = $this->lines('storage_units')->last();
        $this->assertNotNull($line);
        $this->assertSame('delta', $line->operation);
        $this->assertEquals(['column' => 'occupied_kg', 'delta' => 250], json_decode($line->payload, true));
    }

    public function test_proposal_update_records_deleted_line_items(): void
    {
        $customer = $this->fixture('customers', [
            'customer_code' => 'C-1', 'customer_type' => 'Local', 'company_name' => 'Co', 'customer_name' => 'Co', 'contact_person' => 'x',
            'email' => 'c@example.test', 'mobile' => '1', 'industry_type' => 'x', 'customer_category' => 'x', 'currency' => 'PKR',
            'payment_terms' => 'x', 'billing_address' => 'x', 'shipping_address' => 'x', 'country' => 'PK', 'city' => 'Lhr',
        ]);
        $proposal = $this->fixture('proposals', [
            'proposal_number' => 'P-1', 'customer_id' => $customer, 'proposal_date' => '2026-11-18', 'valid_until' => '2026-12-18',
            'currency' => 'PKR', 'prepared_by' => 'op',
        ]);
        $item = ['product' => 'Beef', 'quantity' => 1, 'unit' => 'kg', 'unit_price' => 10];
        $old = $this->fixture('proposal_line_items', ['proposal_id' => $proposal] + $item);

        $this->putJson("/api/proposals/{$proposal}", ['customer_id' => $customer, 'line_items' => [$item]])->assertOk();

        $ops = $this->lines('proposal_line_items')->map(fn ($l) => $l->operation.':'.$l->record_id)->all();
        $this->assertContains("delete:{$old}", $ops);
        $this->assertCount(2, $ops); // delete old + upsert new
    }

    public function test_link_evidence_records_each_linked_row(): void
    {
        $slaughter = $this->slaughter('SL-C', 3);
        $base = ['slaughter_id' => 'SL-C', 'capture_set_id' => 'set-1', 'captured_at' => now(), 'source' => 'usb', 'mode' => 'manual',
            'file_path' => 'x.jpg', 'file_size' => 1, 'mime' => 'image/jpeg', 'sha256' => str_repeat('a', 64)];
        $e1 = $this->fixture('capture_evidence', ['uuid' => '11111111-1111-1111-1111-111111111111'] + $base);
        $e2 = $this->fixture('capture_evidence', ['uuid' => '22222222-2222-2222-2222-222222222222'] + $base);
        $recordId = $this->fixture('carcass_weight_records', [
            'slaughter_record_id' => $slaughter, 'hanging_weight' => 1, 'weight_date_time' => now(), 'scale_id' => 's',
            'left_hind_quarter' => 0, 'right_hind_quarter' => 0, 'left_fore_quarter' => 0, 'right_fore_quarter' => 0,
            'final_carcass_weight' => 0, 'piece_photos' => json_encode(['HQ1' => 'evidence:11111111-1111-1111-1111-111111111111']),
        ]);

        CaptureEvidence::linkToRecord(CarcassWeightRecord::find($recordId));

        $lines = $this->lines('capture_evidence');
        $this->assertEqualsCanonicalizing([$e1, $e2], $lines->pluck('record_id')->map(fn ($v) => (int) $v)->all());
        $this->assertEquals($recordId, json_decode($lines[0]->payload, true)['carcass_weight_record_id']);
        // only the link changed: the picture file went with the new row, not again now
        $this->assertSame(['carcass_weight_record_id'], json_decode($lines[0]->changed_columns, true));
        $this->assertFalse((bool) $lines[0]->has_file);
    }

    public function test_mark_all_read_records_notifications(): void
    {
        $n1 = $this->fixture('app_notifications', ['category' => 'Alert', 'title' => 't', 'description' => 'd', 'read' => false]);
        $n2 = $this->fixture('app_notifications', ['category' => 'Event', 'title' => 't', 'description' => 'd', 'read' => false, 'user_id' => $this->user->id]);

        $this->postJson('/api/notifications/mark-all-read')->assertNoContent();

        $lines = $this->lines('app_notifications');
        $this->assertEqualsCanonicalizing([$n1, $n2], $lines->pluck('record_id')->map(fn ($v) => (int) $v)->all());
        $this->assertEquals(1, json_decode($lines[0]->payload, true)['read']);
    }
}
