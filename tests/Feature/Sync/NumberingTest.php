<?php

namespace Tests\Feature\Sync;

use App\Models\Doctor;
use App\Models\User;
use App\Support\Numbering;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NumberingTest extends TestCase
{
    use RefreshDatabase;

    private function doctor(string $code, string $name): void
    {
        Doctor::create(['doctor_code' => $code, 'name' => $name]);
    }

    public function test_today_servers_number_in_order_like_before(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/doctors', ['name' => 'Dr A'])->assertJsonPath('doctor_code', 'DOC-0001');
        $this->postJson('/api/doctors', ['name' => 'Dr B'])->assertJsonPath('doctor_code', 'DOC-0002');
        $this->postJson('/api/doctors', ['name' => 'Dr C'])->assertJsonPath('doctor_code', 'DOC-0003');
    }

    public function test_every_series_hands_out_numbers_in_every_mode(): void
    {
        foreach (\App\Support\NumberSeries::keys() as $series) {
            $this->assertSame(1, Numbering::next($series), $series);
            $this->assertSame(2, Numbering::next($series), $series);
        }

        config(['sync.role' => 'hub']);
        foreach (\App\Support\NumberSeries::keys() as $series) {
            $this->assertSame(['start' => 3, 'end' => 12], Numbering::grant($series, 10, 'factory'), $series);
        }

        config(['sync.role' => 'factory']);
        foreach (\App\Support\NumberSeries::keys() as $series) {
            Numbering::addReserve($series, 3, 12);
            $this->assertSame(3, Numbering::next($series), $series);
        }

        $this->assertSame('CUST-0007', \App\Support\NumberSeries::format('customer', 7));
        $this->assertSame('CH-0002', \App\Support\NumberSeries::format('storage_unit.Chiller', 2));
    }

    public function test_register_starts_after_codes_already_in_the_database(): void
    {
        $this->doctor('DOC-0007', 'Old');

        $this->assertSame('DOC-0008', Numbering::code('doctor'));
    }

    public function test_a_deleted_number_is_not_given_out_again(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/doctors', ['name' => 'Dr A'])->assertJsonPath('doctor_code', 'DOC-0001');
        $id = $this->postJson('/api/doctors', ['name' => 'Dr B'])->assertJsonPath('doctor_code', 'DOC-0002')->json('id');
        $this->deleteJson("/api/doctors/{$id}")->assertSuccessful();

        // the old "highest code + 1" rule would have given DOC-0002 again
        $this->postJson('/api/doctors', ['name' => 'Dr C'])->assertJsonPath('doctor_code', 'DOC-0003');
    }

    public function test_a_number_typed_by_hand_is_skipped(): void
    {
        $this->assertSame('DOC-0001', Numbering::code('doctor'));
        $this->doctor('DOC-0002', 'Typed');

        $this->assertSame('DOC-0003', Numbering::code('doctor'));
    }

    public function test_factory_uses_only_granted_packets(): void
    {
        config(['sync.role' => 'factory']);

        try {
            Numbering::code('doctor');
            $this->fail('expected no numbers without a packet');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('No doctor numbers left', $e->errors()['number'][0]);
        }

        Numbering::addReserve('doctor', 11, 13);
        $this->doctor('DOC-0012', 'Typed');
        $this->assertSame(3, Numbering::reserveLeft('doctor')); // 12 is still in the packet, skipped when reached
        $this->assertSame('DOC-0011', Numbering::code('doctor'));
        $this->assertSame('DOC-0013', Numbering::code('doctor')); // 12 is taken
        $this->assertSame(0, Numbering::reserveLeft('doctor'));

        $this->expectException(ValidationException::class);
        Numbering::code('doctor');
    }

    public function test_factory_moves_on_to_the_next_packet(): void
    {
        config(['sync.role' => 'factory']);
        Numbering::addReserve('doctor', 1, 1);
        Numbering::addReserve('doctor', 21, 22);

        $this->assertSame(['DOC-0001', 'DOC-0021', 'DOC-0022'], [
            Numbering::code('doctor'), Numbering::code('doctor'), Numbering::code('doctor'),
        ]);
    }

    public function test_hub_grants_packets_and_never_uses_them_itself(): void
    {
        config(['sync.role' => 'hub']);

        $this->assertSame(['start' => 1, 'end' => 10], Numbering::grant('doctor', 10, 'factory'));
        $this->assertSame('DOC-0011', Numbering::code('doctor')); // web entry on the hub
        $this->assertSame(['start' => 12, 'end' => 21], Numbering::grant('doctor', 10, 'factory'));
        $this->assertSame('DOC-0022', Numbering::code('doctor'));
        $this->assertDatabaseCount('number_block_grants', 2);
    }

    public function test_hub_packet_starts_after_a_number_typed_by_hand(): void
    {
        $this->doctor('DOC-0040', 'Typed'); // already there (a hub row would need an id in the online range)
        config(['sync.role' => 'hub']);

        $this->assertSame(['start' => 41, 'end' => 50], Numbering::grant('doctor', 10, 'factory'));
    }

    public function test_scoped_ranges_split_by_the_side_that_made_the_parent(): void
    {
        $online = (int) config('sync.id_offset') + 5;

        config(['sync.role' => 'source']);
        $this->assertSame([1, PHP_INT_MAX], Numbering::scopedRange(7));

        config(['sync.role' => 'factory']);
        $this->assertSame([1, 5000], Numbering::scopedRange(7));
        $this->assertSame([5001, PHP_INT_MAX], Numbering::scopedRange($online));

        config(['sync.role' => 'hub']);
        $this->assertSame([5001, PHP_INT_MAX], Numbering::scopedRange(7));
        $this->assertSame([1, 5000], Numbering::scopedRange($online));
    }

    public function test_scoped_numbers_count_up_and_skip_taken(): void
    {
        config(['sync.role' => 'hub']); // parent 7 was made by the factory → hub uses 5001+
        $used = [5002];
        $max = fn (int $lo, int $hi) => 0;
        $taken = function (int $n) use (&$used) {
            return in_array($n, $used, true);
        };

        $this->assertSame(5001, Numbering::scoped('slaughter_lot', 7, $max, $taken));
        $this->assertSame(5003, Numbering::scoped('slaughter_lot', 7, $max, $taken));
        // another lot has its own counter
        $this->assertSame(5001, Numbering::scoped('slaughter_lot', 8, $max, $taken));
    }

    public function test_blocks_endpoint_answers_only_on_the_hub_with_the_key(): void
    {
        config(['sync.key' => 'k-123']);
        $body = ['requests' => [['series' => 'doctor', 'size' => 10], ['series' => 'shipment', 'size' => 5]]];

        config(['sync.role' => 'source']); // only the hub hands out packets
        $this->postJson('/api/sync/blocks', $body, ['X-Sync-Key' => 'k-123'])->assertNotFound();

        config(['sync.role' => 'hub']);
        $this->postJson('/api/sync/blocks', $body, ['X-Sync-Key' => 'wrong'])->assertStatus(401);
        $this->postJson('/api/sync/blocks', ['requests' => [['series' => 'nope', 'size' => 1]]], ['X-Sync-Key' => 'k-123'])
            ->assertStatus(422);
        $this->postJson('/api/sync/blocks', $body, ['X-Sync-Key' => 'k-123'])
            ->assertOk()
            ->assertJsonPath('blocks.0', ['series' => 'doctor', 'start' => 1, 'end' => 10])
            ->assertJsonPath('blocks.1', ['series' => 'shipment', 'start' => 1, 'end' => 5]);
    }

    public function test_factory_refill_tops_up_every_low_series_in_one_call(): void
    {
        config(['sync.role' => 'factory', 'sync.key' => 'k-123', 'sync.target_url' => 'https://hub.test/api', 'sync.reserve_packets' => 3]);
        Numbering::addReserve('doctor', 1, 30); // doctor already full (3 x 10)
        Http::fake(['hub.test/*' => function ($request) {
            $blocks = [];
            $next = 100;
            foreach ($request['requests'] as $ask) {
                $blocks[] = ['series' => $ask['series'], 'start' => $next, 'end' => $next + $ask['size'] - 1];
                $next += 1000;
            }

            return Http::response(['blocks' => $blocks]);
        }]);

        $this->artisan('numbering:refill')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $series = array_column($request['requests'], 'series');

            return $request->hasHeader('X-Sync-Key', 'k-123')
                && ! in_array('doctor', $series, true)
                && in_array('customer', $series, true)
                && collect($request['requests'])->firstWhere('series', 'carton')['size'] === 600;
        });
        $this->assertSame(30, Numbering::reserveLeft('customer'));
        $this->assertSame(600, Numbering::reserveLeft('carton'));
        $this->assertSame(30, Numbering::reserveLeft('doctor'));
    }

    public function test_factory_refill_survives_the_hub_being_down(): void
    {
        config(['sync.role' => 'factory', 'sync.target_url' => 'https://hub.test/api']);
        Http::fake(['hub.test/*' => Http::response('down', 503)]);

        $this->artisan('numbering:refill')->assertSuccessful();
        $this->assertSame(0, Numbering::reserveLeft('customer'));
    }
}
