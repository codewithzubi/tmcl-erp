<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 15 Dec 2026 — Further Processing PDF, Carton tags: label templates (size
// in mm for the label printer, logo, which fields and where), and the
// template a Boneless ID prints its cartons with.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tag_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->decimal('width_mm', 6, 1);
            $table->decimal('height_mm', 6, 1);
            $table->unsignedTinyInteger('copies')->default(2);
            // [{key, x, y, w, h, size, bold, label, text}] — positions in mm.
            $table->json('elements');
            $table->boolean('is_default')->default(false);
            $table->string('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('boneless_batches', function (Blueprint $table) {
            // "builtin:<key>" or the id of a saved tag template.
            $table->string('tag_template', 50)->nullable()->after('default_tare');
        });

        if (config('sync.role') === 'hub' && DB::getDriverName() === 'mysql') {
            $offset = (int) config('sync.id_offset');
            DB::statement("ALTER TABLE `tag_templates` AUTO_INCREMENT = {$offset}"); // sync: recorded (counter only, no rows change)
        }
    }

    public function down(): void
    {
        Schema::table('boneless_batches', function (Blueprint $table) {
            $table->dropColumn('tag_template');
        });
        Schema::dropIfExists('tag_templates');
    }
};
