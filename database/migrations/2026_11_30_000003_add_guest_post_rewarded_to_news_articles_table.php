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
        if (Schema::hasTable('news_articles') && !Schema::hasColumn('news_articles', 'guest_post_rewarded')) {
            Schema::table('news_articles', function (Blueprint $table) {
                $table->boolean('guest_post_rewarded')->default(false)->after('is_guest_post');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('news_articles') && Schema::hasColumn('news_articles', 'guest_post_rewarded')) {
            Schema::table('news_articles', function (Blueprint $table) {
                $table->dropColumn('guest_post_rewarded');
            });
        }
    }
};
