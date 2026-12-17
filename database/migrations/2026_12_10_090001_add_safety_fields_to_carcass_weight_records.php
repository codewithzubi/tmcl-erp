<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Carcass weighing safety (Dec 2026):
// - client_uuid: one fixed id per animal, made by the desktop app when the
//   animal is first weighed. The same save sent twice (slow server, retry)
//   finds its record instead of adding the animal again.
// - piece_hook_weights: the hook weight each piece was weighed with, kept
//   when the piece is locked (a later hook change never moves a locked piece).
// - deleted_at / deleted_by / delete_reason: a deleted animal is only hidden
//   (it can be looked at and restored), never removed from the database.
//   A plain column, not Laravel's SoftDeletes: the delete then travels to the
//   other server as an ordinary change instead of a real delete.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->string('client_uuid', 64)->nullable()->unique()->after('id');
            $table->json('piece_hook_weights')->nullable()->after('piece_weight_locks');
            $table->timestamp('deleted_at')->nullable()->index();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->string('delete_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('carcass_weight_records', function (Blueprint $table) {
            $table->dropUnique(['client_uuid']);
            $table->dropIndex(['deleted_at']);
            $table->dropColumn(['client_uuid', 'piece_hook_weights', 'deleted_at', 'deleted_by', 'delete_reason']);
        });
    }
};
