<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\LogsEvents;
use App\Models\CaptureEvidence;
use App\Models\CarcassWeightRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

// Camera Integration — evidence pictures from the carcass weighing station.
// The desktop app sends each picture as base64 in a JSON body (the shared API
// client only speaks JSON) together with the SHA-256 it calculated on the PC;
// the server re-checks that hash before keeping the file.
class CaptureEvidenceController extends Controller
{
    use LogsEvents;

    private const ALLOWED_MIMES = ['image/webp' => 'webp', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public function index(Request $request)
    {
        return CaptureEvidence::query()
            ->when($request->filled('carcass_weight_record_id'), fn ($q) => $q->where('carcass_weight_record_id', $request->carcass_weight_record_id))
            ->when($request->filled('slaughter_id'), fn ($q) => $q->where('slaughter_id', $request->slaughter_id))
            ->when($request->filled('tag_id'), fn ($q) => $q->where('tag_id', $request->tag_id))
            ->when($request->filled('uuid'), fn ($q) => $q->where('uuid', $request->uuid))
            ->when($request->filled('capture_set_id'), fn ($q) => $q->where('capture_set_id', $request->capture_set_id))
            ->orderBy('captured_at')
            ->orderBy('sequence')
            ->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'carcass_weight_record_id' => ['nullable', 'exists:carcass_weight_records,id'],
            'slaughter_id' => ['required', 'string', 'max:255'],
            'tag_id' => ['nullable', 'string', 'max:255'],
            'piece_code' => ['nullable', 'string', 'max:20'],
            'capture_set_id' => ['required', 'string', 'max:64'],
            'sequence' => ['nullable', 'integer', 'min:1', 'max:255'],
            'captured_at' => ['required', 'date'],
            'source' => ['required', Rule::in(['usb', 'ip'])],
            'camera_name' => ['nullable', 'string', 'max:255'],
            'mode' => ['required', Rule::in(['manual', 'automatic'])],
            'trigger_rule' => ['nullable', 'string', 'max:255'],
            'system_weight' => ['nullable', 'numeric', 'min:0'],
            'sha256' => ['required', 'string', 'size:64'],
            // ~6 MB picture once decoded.
            'image' => ['required', 'string', 'max:8400000'],
        ]);

        // A retried upload of a picture the server already has.
        $existing = CaptureEvidence::where('uuid', $data['uuid'])->first();
        if ($existing) {
            return response()->json($existing, 200);
        }

        $base64 = preg_replace('/^data:[^;]+;base64,/', '', $data['image']);
        $bytes = base64_decode($base64, true);
        if ($bytes === false || $bytes === '') {
            return response()->json(['message' => 'The picture could not be read.'], 422);
        }

        $hash = hash('sha256', $bytes);
        if (! hash_equals(strtolower($data['sha256']), $hash)) {
            $this->logEvent('Carcass Weight', 'Camera Evidence', $data['uuid'], 'Reject', 'Checksum mismatch: '.($data['tag_id'] ?? $data['slaughter_id']));

            return response()->json(['message' => 'The picture was changed or damaged during upload (checksum mismatch).'], 422);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! isset(self::ALLOWED_MIMES[$mime])) {
            return response()->json(['message' => 'Only WebP, JPEG or PNG pictures are accepted.'], 422);
        }

        $path = now()->format('Y/m').'/'.$data['uuid'].'.'.self::ALLOWED_MIMES[$mime];
        $disk = Storage::disk('evidence');
        $disk->put($path, $bytes);

        try {
            $evidence = CaptureEvidence::create([
                ...collect($data)->except(['image', 'sha256'])->all(),
                'sequence' => $data['sequence'] ?? 1,
                'user_id' => auth()->id(),
                'file_path' => $path,
                'file_size' => strlen($bytes),
                'mime' => $mime,
                'sha256' => $hash,
            ]);
        } catch (\Throwable $e) {
            $disk->delete($path);
            throw $e;
        }

        // Uploaded after its Carcass Weight record was saved (offline queue):
        // the record already points at this set.
        if (! $evidence->carcass_weight_record_id) {
            $record = CarcassWeightRecord::whereRaw("JSON_SEARCH(piece_photos, 'one', ?) IS NOT NULL", [CaptureEvidence::REF_PREFIX.$evidence->uuid])->first()
                ?? CarcassWeightRecord::whereIn('id', CaptureEvidence::where('capture_set_id', $evidence->capture_set_id)->whereNotNull('carcass_weight_record_id')->pluck('carcass_weight_record_id'))->first();
            if ($record) {
                $evidence->update(['carcass_weight_record_id' => $record->id]);
            }
        }

        $this->logEvent('Carcass Weight', 'Camera Evidence', $evidence->id, 'Create', $evidence->tag_id ?? $evidence->slaughter_id);

        return response()->json($evidence, 201);
    }

    // Only the Carcass Weight link can change — pictures taken in the wizard
    // are uploaded before their record exists.
    public function update(Request $request, CaptureEvidence $captureEvidence)
    {
        $data = $request->validate([
            'carcass_weight_record_id' => ['nullable', 'exists:carcass_weight_records,id'],
        ]);

        $captureEvidence->update($data);
        $this->logEvent('Carcass Weight', 'Camera Evidence', $captureEvidence->id, 'Update', (string) ($data['carcass_weight_record_id'] ?? ''));

        return $captureEvidence;
    }

    // Addressed by uuid — that is what Carcass Weight stores ("evidence:<uuid>").
    // ?thumb=1 is the small picture on screens and is not logged; opening it
    // full size (View) and ?download=1 (Download) are.
    public function file(Request $request, string $uuid)
    {
        $captureEvidence = CaptureEvidence::where('uuid', $uuid)->firstOrFail();
        $disk = Storage::disk('evidence');
        if (! $disk->exists($captureEvidence->file_path)) {
            return response()->json(['message' => 'The picture file is missing on the server.'], 404);
        }

        $download = $request->boolean('download');
        if (! $request->boolean('thumb')) {
            $this->logEvent('Carcass Weight', 'Camera Evidence', $captureEvidence->id, $download ? 'Download' : 'View');
        }

        $name = basename($captureEvidence->file_path);

        return $download
            ? $disk->download($captureEvidence->file_path, $name)
            : $disk->response($captureEvidence->file_path, $name);
    }

    public function destroy(CaptureEvidence $captureEvidence)
    {
        $this->logEvent('Carcass Weight', 'Camera Evidence', $captureEvidence->id, 'Delete', $captureEvidence->tag_id ?? $captureEvidence->slaughter_id);
        Storage::disk('evidence')->delete($captureEvidence->file_path);
        $captureEvidence->delete();

        return response()->noContent();
    }
}
