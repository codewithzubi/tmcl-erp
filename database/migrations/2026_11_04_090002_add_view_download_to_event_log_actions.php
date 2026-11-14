<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Camera Integration — every view and download of a camera evidence picture
// is logged, so the Event Log needs those two actions.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE event_logs MODIFY action ENUM('Create','Update','Delete','Approve','Reject','Login','Logout','View','Download') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("UPDATE event_logs SET action = 'Update' WHERE action IN ('View','Download')");
        DB::statement("ALTER TABLE event_logs MODIFY action ENUM('Create','Update','Delete','Approve','Reject','Login','Logout') NOT NULL");
    }
};
