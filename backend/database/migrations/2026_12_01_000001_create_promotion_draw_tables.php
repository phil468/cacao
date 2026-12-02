<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotion_draw_exclusions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promotion_id')->constrained()->restrictOnDelete();
            $table->foreignId('participant_id')->constrained('promo_participants')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->timestamps();
            $table->unique(['promotion_id', 'participant_id']);
        });
        Schema::create('promotion_draws', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promotion_id')->unique()->constrained()->restrictOnDelete();
            $table->uuid('public_id')->unique();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('entry_count');
            $table->char('entries_hash', 64);
            $table->timestamp('frozen_at');
        });
        Schema::create('promotion_draw_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('draw_id')->constrained('promotion_draws')->restrictOnDelete();
            $table->foreignId('code_id')->constrained('promo_codes')->restrictOnDelete();
            $table->foreignId('participant_id')->constrained('promo_participants')->restrictOnDelete();
            $table->string('ticket', 6);
            $table->string('first_name', 120);
            $table->string('masked_phone', 12);
            $table->unique(['draw_id', 'code_id']);
        });
        Schema::create('promotion_draw_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('draw_id')->constrained('promotion_draws')->restrictOnDelete();
            $table->foreignId('entry_id')->constrained('promotion_draw_entries')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedTinyInteger('prize_rank');
            $table->unsignedSmallInteger('countdown_seconds');
            $table->timestamp('reveal_at');
            $table->timestamp('created_at');
            $table->unique(['draw_id', 'prize_rank']);
            $table->unique(['draw_id', 'entry_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('promotion_draws')->exists() || DB::table('promotion_draw_exclusions')->exists()) {
            throw new RuntimeException('Refusing to erase draw records or exclusions.');
        }
        Schema::dropIfExists('promotion_draw_results');
        Schema::dropIfExists('promotion_draw_entries');
        Schema::dropIfExists('promotion_draws');
        Schema::dropIfExists('promotion_draw_exclusions');
    }
};
