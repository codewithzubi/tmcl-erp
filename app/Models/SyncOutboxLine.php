<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncOutboxLine extends Model
{
    protected $table = 'sync_outbox';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'has_file' => 'boolean',
        'sent_at' => 'datetime',
        'created_at' => 'datetime',
        'attempts' => 'integer',
    ];
}
