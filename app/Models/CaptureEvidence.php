<?php

namespace App\Models;

use App\Support\Sync\SyncOutbox;
use Illuminate\Database\Eloquent\Model;

class CaptureEvidence extends Model
{
    protected $table = 'capture_evidence';

    public const REF_PREFIX = 'evidence:';

    protected $fillable = [
        'uuid', 'carcass_weight_record_id', 'slaughter_id', 'tag_id', 'piece_code',
        'capture_set_id', 'sequence', 'captured_at', 'source', 'camera_name', 'mode',
        'trigger_rule', 'system_weight', 'user_id', 'file_path', 'file_size', 'mime', 'sha256',
    ];

    // Where the file sits on the server's disk is an internal detail.
    protected $hidden = ['file_path'];

    protected $casts = [
        'sequence' => 'integer',
        'captured_at' => 'datetime',
        'system_weight' => 'decimal:2',
        'file_size' => 'integer',
    ];

    // Carcass Weight's piece_photos holds "evidence:<uuid>" (the first picture
    // of a capture set) — link every picture of those sets to the record.
    public static function linkToRecord(CarcassWeightRecord $record): void
    {
        $uuids = collect($record->piece_photos ?? [])
            ->filter(fn ($v) => is_string($v) && str_starts_with($v, self::REF_PREFIX))
            ->map(fn ($v) => substr($v, strlen(self::REF_PREFIX)))
            ->values();
        if ($uuids->isEmpty()) {
            return;
        }

        $sets = static::whereIn('uuid', $uuids)->pluck('capture_set_id');
        $ids = static::whereIn('capture_set_id', $sets)
            ->where(fn ($q) => $q->whereNull('carcass_weight_record_id')->orWhere('carcass_weight_record_id', '!=', $record->id))
            ->pluck('id')->all();
        static::whereIn('id', $ids)->update(['carcass_weight_record_id' => $record->id]); // sync: recorded
        SyncOutbox::recordRows('capture_evidence', $ids, ['carcass_weight_record_id']);
    }

    public function carcassWeightRecord()
    {
        return $this->belongsTo(CarcassWeightRecord::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
