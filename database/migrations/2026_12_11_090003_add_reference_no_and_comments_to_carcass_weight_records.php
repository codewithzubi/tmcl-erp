<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Client list 8-12-2026 point 25 — two optional fields in New Weighing
// Session > Animal Selection, saved on every animal of that batch.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->string('reference_no', 100)->nullable()->after('teeth');
            $table->text('comments')->nullable()->after('reference_no');
        });
    }

    public function down(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->dropColumn(['reference_no', 'comments']);
        });
    }
};
