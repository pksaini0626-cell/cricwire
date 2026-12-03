<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('news_articles', function (Blueprint $table) {
            if (!Schema::hasColumn('news_articles', 'external_match_id')) {
                $table->string('external_match_id', 64)->nullable()->after('match_id')->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('news_articles', function (Blueprint $table) {
            if (Schema::hasColumn('news_articles', 'external_match_id')) {
                $table->dropIndex(['external_match_id']);
                $table->dropColumn('external_match_id');
            }
        });
    }
};
