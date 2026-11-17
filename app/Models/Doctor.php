<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Doctor extends Model
{
    protected $fillable = [
        'doctor_code', 'registration_no', 'name', 'phone_no', 'email', 'address',
        'shift_allocation', 'attachment_name', 'attachment_file_type',
        'attachment_file_data', 'attachment_title', 'attachment_description',
    ];

    // The base64 attachment can be megabytes: lists leave it out and the
    // single-record endpoint adds it back.
    protected $hidden = ['attachment_file_data'];
}
