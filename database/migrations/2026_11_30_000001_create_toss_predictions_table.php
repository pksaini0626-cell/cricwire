<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('toss_predictions')) {
            Schema::create('toss_predictions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('match_id', 64)->index();
                $table->string('match_title', 200);
                $table->string('match_format', 30)->nullable();
                $table->string('team_a', 100);
                $table->string('team_b', 100);
                $table->string('predicted_team', 100);
                $table->string('actual_toss_winner', 100)->nullable();
                $table->string('toss_decision_text', 255)->nullable();
                $table->unsignedInteger('entry_gems');
                $table->unsignedInteger('payout_gems')->default(0);
                $table->string('status', 20)->default('pending')->index();
                $table->timestamp('match_starts_at')->nullable();
                $table->timestamp('locks_at')->nullable();
                $table->timestamp('settled_at')->nullable();
                $table->timestamps();

                $table->index('user_id');
                $table->unique(['user_id', 'match_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('toss_predictions');
    }
};
