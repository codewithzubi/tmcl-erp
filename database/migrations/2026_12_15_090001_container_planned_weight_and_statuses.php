<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 15 Dec 2026 — Further Processing PDF, Container Management: a planned
// (target) weight per container, and only three statuses: Pending,
// Processing, Exported. The status now follows the meat on its own; the
// `status` column only holds a status an authorised user set by hand
// (NULL = automatic). Old "Closed" = Exported, old "Open" = automatic.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('containers', function (Blueprint $table) {
            $table->decimal('planned_weight', 12, 2)->nullable()->after('serial');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE containers MODIFY status ENUM('Open','Closed','Pending','Processing','Exported') NULL DEFAULT NULL");
            DB::table('containers')->where('status', 'Closed')->update(['status' => 'Exported']); // sync: local (both servers run this migration)
            DB::table('containers')->where('status', 'Open')->update(['status' => null]); // sync: local (both servers run this migration)
            DB::statement("ALTER TABLE containers MODIFY status ENUM('Pending','Processing','Exported') NULL DEFAULT NULL");
        } else {
            DB::table('containers')->where('status', 'Closed')->update(['status' => 'Exported']); // sync: local (both servers run this migration)
            DB::table('containers')->where('status', 'Open')->update(['status' => null]); // sync: local (both servers run this migration)
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE containers MODIFY status ENUM('Open','Closed','Pending','Processing','Exported') NULL DEFAULT NULL");
            DB::table('containers')->where('status', 'Exported')->update(['status' => 'Closed']); // sync: local
            DB::table('containers')->where('status', '!=', 'Closed')->orWhereNull('status')->update(['status' => 'Open']); // sync: local
            DB::statement("ALTER TABLE containers MODIFY status ENUM('Open','Closed') NOT NULL DEFAULT 'Open'");
        }
        Schema::table('containers', function (Blueprint $table) {
            $table->dropColumn('planned_weight');
        });
    }
};
