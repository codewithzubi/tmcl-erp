<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Online mirror: ids of outbox lines already applied, so a batch re-sent after
// a lost response is skipped instead of failing (e.g. child of a deleted parent).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_applied_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->timestamp('applied_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_applied_lines');
    }
};
