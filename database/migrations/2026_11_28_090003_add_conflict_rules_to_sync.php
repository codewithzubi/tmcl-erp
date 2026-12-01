<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Two-way sync, conflict rules ("the later save wins", per field):
//   sync_outbox.changed_columns / changed_at  which fields a line changes, and when
//   sync_outbox.group_id                      lines of one action travel and apply together
//   sync_outbox.operation                     + "delta" (a counter moved by +/- kg)
//   sync_row_times                            when each field of a row last changed here
//   sync_tombstones                           rows deleted here (a later edit from the other side stays deleted)
//   sync_conflicts                            lines that could not be applied, kept for the admin
// None of the new tables is synced.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_outbox', function (Blueprint $table) {
            $table->string('operation', 10)->change();
            $table->json('changed_columns')->nullable()->after('payload');
            $table->dateTime('changed_at', 6)->nullable()->after('changed_columns');
            $table->string('group_id', 36)->nullable()->index()->after('changed_at');
        });

        Schema::create('sync_row_times', function (Blueprint $table) {
            $table->id();
            $table->string('table_name');
            $table->unsignedBigInteger('record_id');
            $table->json('times');
            $table->unique(['table_name', 'record_id']);
        });

        Schema::create('sync_tombstones', function (Blueprint $table) {
            $table->id();
            $table->string('table_name');
            $table->unsignedBigInteger('record_id');
            $table->dateTime('deleted_at', 6);
            $table->unique(['table_name', 'record_id']);
        });

        Schema::create('sync_conflicts', function (Blueprint $table) {
            $table->id();
            $table->string('origin', 16);
            $table->string('group_id', 36)->nullable();
            $table->json('lines');
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('resolved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_conflicts');
        Schema::dropIfExists('sync_tombstones');
        Schema::dropIfExists('sync_row_times');
        Schema::table('sync_outbox', function (Blueprint $table) {
            $table->dropColumn(['changed_columns', 'changed_at', 'group_id']);
        });
    }
};
