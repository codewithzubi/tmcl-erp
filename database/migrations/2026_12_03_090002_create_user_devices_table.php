<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Desktop app laptop lock: a user with device_lock on can sign in to the
// desktop app only on laptops an administrator approved. The web app is not
// checked.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('device_lock')->default(false)->after('status');
        });

        Schema::create('user_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_id', 64);
            $table->string('device_name')->nullable();
            $table->enum('status', ['Pending', 'Approved'])->default('Pending');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            // Not unique: the factory and the online server may each write down the
            // same new laptop before sync meets; a unique key would stop the sync.
            $table->index(['user_id', 'device_id']);
        });

        // Two-way sync: rows made on the online server take ids from the
        // offset up (what sync:hub-setup does for the older tables).
        if (config('sync.role') === 'hub' && DB::getDriverName() === 'mysql') {
            $offset = (int) config('sync.id_offset');
            DB::statement("ALTER TABLE `user_devices` AUTO_INCREMENT = {$offset}"); // sync: recorded (counter only, no rows change)
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_devices');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('device_lock');
        });
    }
};
