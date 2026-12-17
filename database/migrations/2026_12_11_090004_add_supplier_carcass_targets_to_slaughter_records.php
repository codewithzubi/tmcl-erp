<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Client list 8-12-2026 point 16 — Target Carcass Count per supplier of a
// Slaughter ID: {"<supplier id>": <count>}, set from Carcass Weight.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('slaughter_records', function (Blueprint $table) {
            $table->json('supplier_carcass_targets')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('slaughter_records', function (Blueprint $table) {
            $table->dropColumn('supplier_carcass_targets');
        });
    }
};
