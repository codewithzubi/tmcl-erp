<?php

namespace App\Http\Controllers;

use App\Support\Sync\SchemaVersion;
use App\Support\Sync\SyncOutbox;
use App\Support\Sync\SyncRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Online mirror: applies a batch of outbox lines from the factory Local
 * Server, in order, all or nothing. Same ids as local; replaying a batch
 * gives the same rows.
 */
class SyncReceiveController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! SyncRole::isMirror()) {
            abort(404);
        }

        $key = (string) config('sync.key');
        if ($key === '' || ! hash_equals($key, (string) $request->header('X-Sync-Key'))) {
            return response()->json(['message' => 'Invalid sync key.'], 401);
        }

        $data = $request->validate([
            'schema_version' => ['required', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.table_name' => ['required', 'string'],
            'lines.*.record_id' => ['required', 'integer'],
            'lines.*.operation' => ['required', 'in:upsert,delete'],
            'lines.*.payload' => ['nullable', 'array'],
            'lines.*.file' => ['nullable', 'array'],
        ]);

        if ($data['schema_version'] !== SchemaVersion::current()) {
            return response()->json(['message' => 'Online server ka version alag hai — pehle online update karo'], 409);
        }

        // Check every line before touching anything.
        $files = [];
        foreach ($data['lines'] as $line) {
            $table = $line['table_name'];
            if (! SyncOutbox::isSynced($table) || ! Schema::hasTable($table)) {
                return $this->badLine($line, "Table not allowed: {$table}");
            }
            if ($line['operation'] === 'upsert' && empty($line['payload'])) {
                return $this->badLine($line, 'Upsert without payload');
            }
            if (! empty($line['file'])) {
                $file = $line['file'];
                $path = (string) ($file['path'] ?? '');
                $bytes = base64_decode((string) ($file['base64'] ?? ''), true);
                if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/') || str_contains($path, ':') || str_contains($path, chr(92))) {
                    return $this->badLine($line, 'Bad file path');
                }
                if ($bytes === false || ! hash_equals((string) ($file['sha256'] ?? ''), hash('sha256', $bytes))) {
                    return $this->badLine($line, 'File checksum does not match');
                }
                $files[] = [$path, $bytes];
            }
        }

        $current = null;
        try {
            DB::transaction(function () use ($data, $files, &$current) {
                foreach ($data['lines'] as $line) {
                    $current = $line;
                    $query = DB::table($line['table_name']);
                    if ($line['operation'] === 'delete') {
                        $query->where('id', $line['record_id'])->delete(); // sync: recorded (mirror applies source lines)
                    } else {
                        $row = ['id' => $line['record_id']] + $line['payload'];
                        $row['id'] = $line['record_id'];
                        $query->upsert([$row], ['id']); // sync: recorded (mirror applies source lines)
                    }
                }
                $current = null;
                foreach ($files as [$path, $bytes]) {
                    if (! Storage::disk('evidence')->put($path, $bytes)) {
                        throw new \RuntimeException("Could not write file {$path}");
                    }
                }
            });
        } catch (Throwable $e) {
            report($e);
            $line = $current ?? end($data['lines']);

            return $this->badLine($line, $e->getMessage());
        }

        return response()->json(['applied_through' => (int) max(array_column($data['lines'], 'id'))]);
    }

    private function badLine(array $line, string $message): JsonResponse
    {
        return response()->json(['message' => mb_substr($message, 0, 500), 'line_id' => (int) $line['id']], 422);
    }
}
