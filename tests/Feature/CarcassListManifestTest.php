<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// 15 Dec 2026 — the apps keep the carcass list on the PC and download only
// animals whose fingerprint changed. The manifest must match the full list
// exactly and see every change, however it was made.
class CarcassListManifestTest extends TestCase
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

    private function create(int $serial): int
    {
        return $this->postJson('/api/carcass-weight-records', [
            'slaughter_record_id' => $this->slaughterId, 'carcass_animal_id' => "{$serial}/Cow/Cow/2026-12-03/Naeem/CIS",
            'hanging_weight' => 0, 'manual_override' => true, 'weight_date_time' => '2026-12-03 10:00:00', 'scale_id' => 'N/A',
            'right_fore_quarter' => 0, 'left_fore_quarter' => 0, 'right_hind_quarter' => 0, 'left_hind_quarter' => 0,
            'final_carcass_weight' => 0, 'cut_type' => 'Quarter', 'in_progress' => true,
        ])->assertCreated()->json('id');
    }

    private function manifest(): array
    {
        $m = $this->getJson('/api/carcass-weight-records/manifest')->assertOk()->json();
        $this->assertIsString($m['format']);
        $this->assertCount(count($m['ids']), $m['h']);

        return array_combine($m['ids'], $m['h']);
    }

    public function test_manifest_matches_the_full_list_and_sees_every_change(): void
    {
        $a = $this->create(1);
        $b = $this->create(2);
        $c = $this->create(3);
        // Same created_at for all: the order must still be the same in both.
        DB::table('carcass_weight_records')->update(['created_at' => '2026-12-03 10:00:00']);

        $list = $this->getJson('/api/carcass-weight-records')->assertOk()->json();
        $first = $this->manifest();
        $this->assertSame(array_column($list, 'id'), array_keys($first));

        // A change made straight in the database (no app, no updated_at) is seen.
        DB::table('carcass_weight_records')->where('id', $b)->update(['comments' => 'by hand']);
        $second = $this->manifest();
        $this->assertSame($first[$a], $second[$a]);
        $this->assertNotSame($first[$b], $second[$b]);
        $this->assertSame($first[$c], $second[$c]);

        // null → '' is a change too.
        DB::table('carcass_weight_records')->where('id', $c)->update(['reference_no' => '']);
        $this->assertNotSame($second[$c], $this->manifest()[$c]);

        // ?ids= gives exactly those animals, newest first, like the full list.
        $some = $this->getJson("/api/carcass-weight-records?ids={$c},{$a}")->assertOk()->json();
        $this->assertSame([$c, $a], array_column($some, 'id'));
        $this->assertSame('by hand', collect($this->getJson("/api/carcass-weight-records?ids={$b}")->json())->first()['comments']);

        // A deleted animal leaves the manifest, like the list.
        DB::table('carcass_weight_records')->where('id', $a)->update(['deleted_at' => now()]);
        $this->assertArrayNotHasKey($a, $this->manifest());
        $this->assertNotContains($a, array_column($this->getJson('/api/carcass-weight-records')->json(), 'id'));
    }

    public function test_manifest_and_ids_go_through_the_bundle(): void
    {
        $a = $this->create(1);
        $parts = $this->getJson('/api/bundle?paths='.urlencode('/carcass-weight-records/manifest,/slaughter-records'))->assertOk()->json();
        $this->assertSame(200, $parts['/carcass-weight-records/manifest']['status']);
        $this->assertSame([$a], $parts['/carcass-weight-records/manifest']['body']['ids']);
    }
}
