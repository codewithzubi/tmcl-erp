<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Camera Integration, Phase 1 — one row per evidence picture taken at the
// carcass weighing station. The picture itself lives on the "evidence" disk
// (config/filesystems.php), not in MySQL; this row holds where it is, what it
// belongs to, and its SHA-256 so any later change to the file is detectable.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('capture_evidence', function (Blueprint $table) {
            $table->id();
            // Generated on the PC at capture time — a retried upload sends the
            // same uuid, so it can never be stored twice.
            $table->uuid('uuid')->unique();
            // Wizard pictures are taken before the Carcass Weight record is
            // saved, so the link is filled in afterwards.
            $table->foreignId('carcass_weight_record_id')->nullable()->constrained('carcass_weight_records')->nullOnDelete();
            $table->string('slaughter_id');
            $table->string('tag_id')->nullable();
            $table->string('piece_code', 20)->nullable();
            $table->string('capture_set_id', 64);
            $table->unsignedTinyInteger('sequence')->default(1);
            $table->dateTime('captured_at');
            $table->enum('source', ['usb', 'ip']);
            $table->string('camera_name')->nullable();
            $table->enum('mode', ['manual', 'automatic']);
            $table->string('trigger_rule')->nullable();
            $table->decimal('system_weight', 10, 2)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('file_path');
            $table->unsignedInteger('file_size');
            $table->string('mime', 50);
            $table->char('sha256', 64);
            $table->timestamps();

            $table->index('slaughter_id');
            $table->index('capture_set_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('capture_evidence');
    }
};
