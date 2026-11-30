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
        if (!Schema::hasTable('article_comments')) {
            Schema::create('article_comments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('news_article_id')->constrained('news_articles')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('parent_id')->nullable()->constrained('article_comments')->cascadeOnDelete();
                $table->text('body');
                $table->string('status', 20)->default('approved')->index();
                $table->unsignedInteger('likes_count')->default(0);
                $table->unsignedInteger('gems_awarded')->default(0);
                $table->timestamps();

                $table->index(['news_article_id', 'status', 'parent_id'], 'ac_article_status_parent_idx');
                $table->index(['user_id', 'created_at'], 'ac_user_created_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('article_comments');
    }
};
