<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 15 Dec 2026 — Further Processing PDF §D–G: where each carton is now
// (Boneless → Blast Freezer / Freezer / Chiller → Loading → Exported), every
// move it made, and the shipment that took it out (loaded first, then
// dispatched = Exported).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carton_shipments', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->index();
            $table->unsignedInteger('serial');
            $table->foreignId('container_id')->nullable()->constrained('containers')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('consignee')->nullable();
            $table->string('destination')->nullable();
            $table->string('export_mode', 10)->nullable();
            $table->string('export_reference')->nullable();
            $table->json('mode_details')->nullable();
            // Two steps: Load (status Loading, loaded_at) → Dispatch (status Exported, shipped_at).
            $table->string('status', 20)->default('Loading')->index();
            $table->dateTime('loaded_at');
            $table->dateTime('shipped_at')->nullable();
            $table->string('loaded_by')->nullable();
            $table->string('dispatched_by')->nullable();
            $table->unsignedInteger('carton_count')->default(0);
            $table->decimal('net_weight', 12, 2)->default(0);
            $table->text('remarks')->nullable();
            $table->string('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('boneless_cartons', function (Blueprint $table) {
            $table->string('location', 20)->default('Boneless')->after('weight_history')->index();
            $table->string('storage_name', 100)->nullable()->after('location');
            $table->dateTime('location_at')->nullable()->after('storage_name');
            $table->foreignId('carton_shipment_id')->nullable()->after('location_at')->constrained('carton_shipments')->nullOnDelete();
        });

        Schema::create('carton_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('boneless_carton_id')->constrained('boneless_cartons')->cascadeOnDelete();
            $table->foreignId('boneless_batch_id')->nullable()->constrained('boneless_batches')->nullOnDelete();
            $table->string('from_location', 20);
            $table->string('from_storage', 100)->nullable();
            $table->string('to_location', 20);
            $table->string('to_storage', 100)->nullable();
            $table->dateTime('moved_at');
            $table->string('moved_by')->nullable();
            $table->foreignId('carton_shipment_id')->nullable()->constrained('carton_shipments')->nullOnDelete();
            $table->string('remarks', 500)->nullable();
            $table->timestamps();
            $table->index(['boneless_batch_id', 'moved_at']);
        });

        if (config('sync.role') === 'hub' && DB::getDriverName() === 'mysql') {
            $offset = (int) config('sync.id_offset');
            DB::statement("ALTER TABLE `carton_shipments` AUTO_INCREMENT = {$offset}"); // sync: recorded (counter only, no rows change)
            DB::statement("ALTER TABLE `carton_movements` AUTO_INCREMENT = {$offset}"); // sync: recorded (counter only, no rows change)
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('carton_movements');
        Schema::table('boneless_cartons', function (Blueprint $table) {
            $table->dropConstrainedForeignId('carton_shipment_id');
            $table->dropColumn(['location', 'storage_name', 'location_at']);
        });
        Schema::dropIfExists('carton_shipments');
    }
};
