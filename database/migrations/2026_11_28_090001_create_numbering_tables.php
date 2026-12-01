<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Two-way sync, numbering. Business numbers (CUST-0001, SHP-0001, …) come
// from one register per series instead of "max(id) + 1":
//   number_series        the register on the server that hands numbers out
//                        (today's servers, and the online "hub")
//   number_reserve       numbers the factory Local Server holds in advance
//                        (packets granted by the hub)
//   number_block_grants  the hub's log of which packet went where
// None of these tables is synced.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('number_series', function (Blueprint $table) {
            $table->id();
            $table->string('series')->unique();
            $table->unsignedBigInteger('next_value');
            $table->timestamps();
        });

        Schema::create('number_reserve', function (Blueprint $table) {
            $table->id();
            $table->string('series')->index();
            $table->unsignedBigInteger('start_value');
            $table->unsignedBigInteger('end_value');
            $table->unsignedBigInteger('next_value');
            $table->timestamps();
        });

        Schema::create('number_block_grants', function (Blueprint $table) {
            $table->id();
            $table->string('series')->index();
            $table->unsignedBigInteger('start_value');
            $table->unsignedBigInteger('end_value');
            $table->string('holder', 32);
            $table->timestamp('granted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('number_block_grants');
        Schema::dropIfExists('number_reserve');
        Schema::dropIfExists('number_series');
    }
};
