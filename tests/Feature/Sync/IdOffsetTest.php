<?php

namespace Tests\Feature\Sync;

use App\Support\Sync\IdOffset;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** ALTER TABLE ends a transaction, so this one migrates instead of rolling back. */
class IdOffsetTest extends TestCase
{
    use DatabaseMigrations;

    public function test_hub_setup_moves_every_synced_table_to_the_online_range(): void
    {
        config(['sync.role' => 'hub', 'sync.id_offset' => 1_000_000_000]);
        $this->assertContains('doctors', IdOffset::tablesBelow());
        $this->assertNotContains('sessions', IdOffset::tablesBelow()); // never synced

        $this->artisan('sync:hub-setup')->assertSuccessful();

        $this->assertSame([], IdOffset::tablesBelow());
        $id = DB::table('doctors')->insertGetId(['doctor_code' => 'DOC-0001', 'name' => 'Dr Web']); // sync: recorded (test)
        $this->assertSame(1_000_000_000, $id);

        // a factory row (lower id) arriving later keeps its id and does not move the counter down
        DB::table('doctors')->insert(['id' => 12, 'doctor_code' => 'DOC-0012', 'name' => 'Dr Factory']); // sync: recorded (test)
        $this->assertSame(1_000_000_001, DB::table('doctors')->insertGetId(['doctor_code' => 'DOC-0002', 'name' => 'Dr Web 2'])); // sync: recorded (test)
    }

    public function test_hub_setup_refuses_on_other_roles(): void
    {
        config(['sync.role' => 'factory']);

        $this->artisan('sync:hub-setup')->assertFailed();
    }
}
