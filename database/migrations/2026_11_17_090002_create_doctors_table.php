<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Setups > Doctor — moved off each PC's localStorage onto the server.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctors', function (Blueprint $table) {
            $table->id();
            $table->string('doctor_code')->unique();
            $table->string('registration_no')->nullable();
            $table->string('name')->unique();
            $table->string('phone_no')->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->string('shift_allocation')->nullable();
            $table->string('attachment_name')->nullable();
            $table->string('attachment_file_type')->nullable();
            $table->longText('attachment_file_data')->nullable();
            $table->string('attachment_title')->nullable();
            $table->text('attachment_description')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctors');
    }
};
