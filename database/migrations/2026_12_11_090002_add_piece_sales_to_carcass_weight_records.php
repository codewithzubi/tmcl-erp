<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Client list 8-12-2026 points 12-13 — a rejected piece that was re-weighed
// can be given to another customer / commercial agent at End Slaughter.
// Per piece: {"HQ1": {"customer_id": 7, "agent": "Ali", "from_customer_id": 3, "at": ..., "by": ...}}.
// The piece's customer itself is written to piece_customers (read everywhere).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->json('piece_sales')->nullable()->after('piece_rejections');
        });
    }

    public function down(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->dropColumn('piece_sales');
        });
    }
};
