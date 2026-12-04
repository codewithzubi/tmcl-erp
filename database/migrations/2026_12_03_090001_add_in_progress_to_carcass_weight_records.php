<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Carcass Weight saves an animal the moment a piece is locked. Until the
// weighing session's final Save it is "in progress": shown in the Carcass
// Weight list, left out of reports, Tag Assignment and Approve.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->boolean('in_progress')->default(false)->after('supervisor_approval');
        });
    }

    public function down(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->dropColumn('in_progress');
        });
    }
};
