<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // an invitation by callsign: pending until the agent joins (row deleted) or declines (row kept, so
        // they can't be asked again). It goes with the op or the account.
        Schema::create('op_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('op_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 10)->default('pending');
            $table->timestamps();
            $table->unique(['op_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('accepts_invites')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('op_invites');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('accepts_invites'));
    }
};
