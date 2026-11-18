<?php

namespace Tests\Feature\Sync;

use App\Models\SyncOutboxLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PushTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sync.role' => 'source', 'sync.target_url' => 'https://mirror.test/api', 'sync.key' => 'test-key']);
    }

    private function line(array $extra = []): SyncOutboxLine
    {
        return SyncOutboxLine::create($extra + [
            'table_name' => 'doctors', 'record_id' => 1, 'operation' => 'upsert',
            'payload' => json_encode(['id' => 1, 'name' => 'Dr A']), 'has_file' => false, 'attempts' => 0, 'created_at' => now(),
        ]);
    }

    private function fakeMirrorOk(): void
    {
        Http::fake(['mirror.test/*' => fn (Request $r) => Http::response(['applied_through' => max(array_column($r['lines'], 'id'))])]);
    }

    private function unsent(): int
    {
        return SyncOutboxLine::whereNull('sent_at')->count();
    }

    public function test_sends_in_order_and_marks_sent(): void
    {
        $ids = [$this->line()->id, $this->line()->id, $this->line()->id];
        $this->fakeMirrorOk();

        $this->artisan('sync:push')->assertExitCode(0);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://mirror.test/api/sync/receive'
            && $r->hasHeader('X-Sync-Key', 'test-key')
            && array_column($r['lines'], 'id') === $ids
            && is_string($r['schema_version']));
        $this->assertSame(0, $this->unsent());
    }

    public function test_batches_split_at_200(): void
    {
        for ($i = 0; $i < 450; $i++) {
            $this->line();
        }
        $this->fakeMirrorOk();

        $this->artisan('sync:push')->assertExitCode(0);

        $sizes = [];
        Http::assertSent(function (Request $r) use (&$sizes) {
            $sizes[] = count($r['lines']);

            return true;
        });
        $this->assertSame([200, 200, 50], $sizes);
        $this->assertSame(0, $this->unsent());
    }

    public function test_batch_stops_at_byte_limit_but_always_takes_first_line(): void
    {
        config(['sync.batch_bytes' => 100]);
        $big = str_repeat('x', 300);
        $this->line(['payload' => json_encode(['id' => 1, 'name' => $big])]);
        $this->line(['payload' => json_encode(['id' => 2, 'name' => $big])]);
        $this->fakeMirrorOk();

        $this->artisan('sync:push')->assertExitCode(0);

        Http::assertSentCount(2);
        $this->assertSame(0, $this->unsent());
    }

    public function test_failure_stops_and_records_error(): void
    {
        $first = $this->line();
        $this->line();
        $down = true;
        Http::fake(['mirror.test/*' => function (Request $r) use (&$down) {
            return $down
                ? Http::response(['message' => 'Server Error'], 500)
                : Http::response(['applied_through' => max(array_column($r['lines'], 'id'))]);
        }]);

        $this->artisan('sync:push')->assertExitCode(0);

        $this->assertSame(2, $this->unsent());
        $first->refresh();
        $this->assertSame(1, $first->attempts);
        $this->assertStringContainsString('500', $first->last_error);

        $down = false;
        $this->artisan('sync:push')->assertExitCode(0);
        $this->assertSame(0, $this->unsent());
        // Once it went through, the old error no longer shows in Server Settings.
        $this->assertNull($first->refresh()->last_error);
    }

    public function test_422_stays_blocked_on_that_line(): void
    {
        $first = $this->line();
        $this->line();
        Http::fake(['mirror.test/*' => Http::response(['message' => 'Table not allowed', 'line_id' => $first->id], 422)]);

        $this->artisan('sync:push');
        $this->artisan('sync:push');

        $this->assertSame(2, $first->refresh()->attempts);
        $this->assertStringContainsString('Table not allowed', $first->last_error);
        $this->assertSame(2, $this->unsent());
    }

    public function test_connection_error_recorded_not_thrown(): void
    {
        $first = $this->line();
        Http::fake(['mirror.test/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('Could not resolve host')]);

        $this->artisan('sync:push')->assertExitCode(0);

        $this->assertSame(1, $first->refresh()->attempts);
        $this->assertStringContainsString('Could not resolve host', $first->last_error);
    }

    public function test_evidence_file_attached_with_sha256(): void
    {
        Storage::fake('evidence');
        Storage::disk('evidence')->put('2026/11/a.jpg', 'jpeg-bytes');
        $this->line(['table_name' => 'capture_evidence', 'has_file' => true, 'payload' => json_encode(['id' => 1, 'file_path' => '2026/11/a.jpg'])]);
        $this->fakeMirrorOk();

        $this->artisan('sync:push');

        Http::assertSent(fn (Request $r) => $r['lines'][0]['file'] === [
            'path' => '2026/11/a.jpg', 'base64' => base64_encode('jpeg-bytes'), 'sha256' => hash('sha256', 'jpeg-bytes'),
        ]);
    }

    public function test_missing_file_does_not_block(): void
    {
        Storage::fake('evidence');
        $ev = $this->line(['table_name' => 'capture_evidence', 'has_file' => true, 'payload' => json_encode(['id' => 1, 'file_path' => '2026/11/gone.jpg'])]);
        $this->line();
        $this->fakeMirrorOk();

        $this->artisan('sync:push');

        Http::assertSent(fn (Request $r) => ! array_key_exists('file', $r['lines'][0]));
        $this->assertSame(0, $this->unsent());
        $this->assertSame('File missing on Local Server: 2026/11/gone.jpg', $ev->refresh()->last_error);
    }

    public function test_lock_prevents_parallel_runs(): void
    {
        $this->line();
        $this->fakeMirrorOk();
        $lock = Cache::lock('sync-push', 600);
        $this->assertTrue($lock->get());

        $this->artisan('sync:push')->expectsOutputToContain('Another push is running')->assertExitCode(0);

        Http::assertNothingSent();
        $lock->release();
    }

    public function test_old_sent_lines_cleaned(): void
    {
        $old = $this->line(['sent_at' => now()->subDays(31)]);
        $recent = $this->line(['sent_at' => now()->subDays(29)]);
        $unsentOld = $this->line(['created_at' => now()->subDays(60)]);
        Http::fake(['mirror.test/*' => Http::response(['message' => 'down'], 503)]);

        $this->artisan('sync:push');

        $this->assertNull(SyncOutboxLine::find($old->id));
        $this->assertNotNull(SyncOutboxLine::find($recent->id));
        $this->assertNotNull(SyncOutboxLine::find($unsentOld->id));
    }

    public function test_role_off_does_nothing(): void
    {
        config(['sync.role' => 'off']);
        $this->line();
        Http::fake();

        $this->artisan('sync:push')->assertExitCode(0);

        Http::assertNothingSent();
        $this->assertSame(1, $this->unsent());
    }
}
