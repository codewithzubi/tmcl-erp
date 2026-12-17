<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Dec 2026 step 7 — every change of an animal's record adds 1 to its
// version. A save made on an older copy (another PC changed it meanwhile,
// e.g. a supervisor unlocked a piece) is refused instead of undoing it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1)->after('client_uuid');
        });
    }

    public function down(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->dropColumn('version');
        });
    }
};
