<?php

namespace App\Console\Commands;

use App\Services\Cricket\ApiCricketService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class ResetCricketCatalogCommand extends Command
{
    protected $signature = 'cricket:reset-catalog';

    protected $description = 'Safely truncate legacy skipped_series & managed_matches and sync fresh api-cricket.com catalog';

    public function handle(ApiCricketService $apiCricket): int
    {
        $this->info('Truncating legacy skipped_series and managed_matches (preserving finished_matches, news_articles, polls)...');

        DB::statement('SET FOREIGN_KEY_CHECKS=0;');
        DB::table('skipped_series')->truncate();
        DB::table('managed_matches')->truncate();
        DB::statement('SET FOREIGN_KEY_CHECKS=1;');

        $keys = [
            'cricket:skipped_series:lookup',
            'cricket:redis:home',
            'cricket:redis:live_matches',
            'cricket:redis:upcoming_matches',
            'cricket:redis:recent_matches',
        ];

        foreach ($keys as $key) {
            try {
                Cache::forget($key);
            } catch (\Throwable $e) {
                // Ignore
            }
            try {
                Redis::del($key);
            } catch (\Throwable $e) {
                // Ignore
            }
        }

        $this->info('Syncing fresh api-cricket.com series and matches...');
        $result = $apiCricket->syncMatchCatalog();

        $this->info("Done! Synced {$result['series_synced']} series and {$result['matches_synced']} matches.");

        return self::SUCCESS;
    }
}
