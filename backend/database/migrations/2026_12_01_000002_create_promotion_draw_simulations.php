<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotion_draw_simulations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promotion_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('public_id')->unique();
            $table->uuid('submission_id')->unique();
            $table->foreignId('previous_id')->nullable()->unique()->constrained('promotion_draw_simulations')->restrictOnDelete();
            $table->text('reason');
            $table->json('entries');
            $table->char('entries_hash', 64);
            $table->json('results');
            $table->timestamp('created_at');
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('promotion_draw_simulations')->exists()) {
            throw new RuntimeException('Refusing to erase simulation history.');
        }
        Schema::dropIfExists('promotion_draw_simulations');
    }
};
