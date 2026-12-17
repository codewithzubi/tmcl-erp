<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Client list 8-12-2026 point 8 — a locked piece can be REJECTED on the
// weighing screen, and a rejected piece trimmed with MINUS (then accepted
// again). Per piece: {"HQ1": {"status": "rejected" | "reweighed", ...}}.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->json('piece_rejections')->nullable()->after('piece_hook_weights');
        });
    }

    public function down(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->dropColumn('piece_rejections');
        });
    }
};
