<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 15 Dec 2026 — Further Processing PDF, Boneless: a Boneless ID (B-01, B-02 …)
// takes meat from a container and makes cartons, each weighed (gross − tare
// = net), locked, and traceable back to the container, Slaughter IDs and
// suppliers.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boneless_batches', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20);
            $table->unsignedInteger('serial');
            $table->string('department', 100);
            $table->date('boneless_date');
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('consignee')->nullable();
            $table->string('destination')->nullable();
            $table->string('product_name')->nullable();
            $table->foreignId('container_id')->nullable()->constrained()->nullOnDelete();
            $table->string('cut_type', 100)->nullable();
            $table->json('slaughter_record_ids')->nullable();
            $table->date('slaughter_date')->nullable();
            $table->string('supplier_names', 1000)->nullable();
            $table->decimal('input_weight', 12, 2)->nullable();
            $table->decimal('default_tare', 8, 2)->nullable();
            $table->string('remarks', 1000)->nullable();
            $table->string('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            // Not unique: sync must never stop on it; Numbering keeps codes apart.
            $table->index('code');
        });

        Schema::create('boneless_cartons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('boneless_batch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('serial');
            $table->string('carton_code', 40);
            $table->string('cut_type', 100)->nullable();
            $table->decimal('gross_weight', 10, 2);
            $table->decimal('tare_weight', 8, 2)->default(0);
            $table->decimal('net_weight', 10, 2);
            $table->enum('weight_source', ['Scale', 'Typed'])->default('Typed');
            $table->string('scale_id')->nullable();
            $table->dateTime('weighed_at')->nullable();
            $table->string('weighed_by')->nullable();
            $table->boolean('locked')->default(false);
            $table->dateTime('locked_at')->nullable();
            $table->string('locked_by')->nullable();
            // [{at, by, action, gross, tare, net, reason}] — the first weight is never lost.
            $table->json('weight_history')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['boneless_batch_id', 'serial']);
            $table->index('carton_code');
        });

        if (config('sync.role') === 'hub' && DB::getDriverName() === 'mysql') {
            $offset = (int) config('sync.id_offset');
            DB::statement("ALTER TABLE `boneless_batches` AUTO_INCREMENT = {$offset}"); // sync: recorded (counter only, no rows change)
            DB::statement("ALTER TABLE `boneless_cartons` AUTO_INCREMENT = {$offset}"); // sync: recorded (counter only, no rows change)
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('boneless_cartons');
        Schema::dropIfExists('boneless_batches');
    }
};
