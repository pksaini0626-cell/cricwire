<?php

namespace App\Console\Commands;

use App\Http\Controllers\Cricket\SessionController;
use App\Models\ManagedMatch;
use App\Models\SkippedSeries;
use App\Services\Cricket\ApiCricketService;
use App\Services\Cricket\CricketLiveApiService;
use App\Support\LiveEngineConfig;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class CricketRedisWorker extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'cricket:redis-worker';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Continuously syncs CricketLiveAPI data into Redis RAM with quota and viewer protection';

    /**
     * Track scorecard fetch cycle counter per matchId.
     *
     * @var array<int|string, int>
     */
    protected array $matchScorecardCycles = [];

    /**
     * Execute the console command.
     */
    public function handle(CricketLiveApiService $cricketService): void
    {
        $this->info('[' . now()->toDateTimeString() . '] Starting pure in-memory Cricket Redis Worker daemon...');

        while (true) {
            try {
                // Step 1 — Admin Master Switch
                if (!LiveEngineConfig::isEnabled()) {
                    $this->line('[' . now()->toDateTimeString() . '] Live engine disabled via Admin settings. Sleeping 10s...');
                    sleep(10);
                    continue;
                }

                if (config('services.cricketapi.provider') === 'api-cricket.com') {
                    $sleepSec = $this->runApiCricketCycle(app(ApiCricketService::class));
                    sleep($sleepSec);
                    continue;
                }

                // Step 2 — Daily Quota Guard (Hard stop at 4500 calls/day in production; 300 in local)
                $dailyCallKey = 'cricketliveapi:calls:' . now()->format('Y-m-d');
                $dailyCalls = (int) Cache::get($dailyCallKey, 0);
                if (app()->environment('local') && $dailyCalls >= 300) {
                    $this->warn('[' . now()->toDateTimeString() . "] Local daily API quota cap reached ({$dailyCalls}/300 calls). Stopping polling & sleeping 60s...");
                    Log::warning("CricketRedisWorker: Local daily API quota cap reached ({$dailyCalls}/300 calls). Sleeping 60s.");
                    sleep(60);
                    continue;
                }

                if ($dailyCalls >= 4500) {
                    $this->warn('[' . now()->toDateTimeString() . "] Daily API quota limit reached ({$dailyCalls}/4500 calls). Sleeping 60s...");
                    Log::warning("CricketRedisWorker: Daily API quota reached ({$dailyCalls}/4500 calls). Sleeping 60s.");
                    sleep(60);
                    continue;
                }

                // Step 2.5 — Active-Visitor 1-Hour Home Refresh Gate (24 Calls/Day When Idle)
                $hasActiveVisitors = Cache::has('active_site_visitor');
                if (!$hasActiveVisitors) {
                    $lastHomeSync = (int) Cache::get('cricket:idle:last_home_sync', 0);
                    // When idle, refresh homepage at most once every 3600 seconds (1 hour = 24 calls/day)
                    if (time() - $lastHomeSync < 3600 && Cache::has('cricket:redis:home')) {
                        $this->line('[' . now()->toDateTimeString() . '] 0 active site visitors. Homepage in 1-hour sleep mode. Sleeping 60s...');
                        for ($w = 0; $w < 6; $w++) {
                            sleep(10);
                            if (Cache::has('active_site_visitor')) {
                                break;
                            }
                        }
                        continue;
                    }
                    Cache::put('cricket:idle:last_home_sync', time(), 7200);
                }

                // Step 3 — Home Feed Sync
                // Throttle /cricket/matches/live list calls to once every 12s when active to avoid burning daily quota every 2s
                $live = Cache::remember('cricket:redis:feed:live_list_12s', 12, function () use ($cricketService) {
                    return $cricketService->getLiveMatches();
                });

                $upcoming = Cache::remember('cricket:redis:feed:upcoming', 1800, function () use ($cricketService) {
                    return $cricketService->getUpcomingMatches(true);
                });

                $recent = Cache::remember('cricket:redis:feed:recent', 1800, function () use ($cricketService) {
                    return $cricketService->getRecentMatches(true);
                });

                // Filter out matches not covered or in skipped series
                $skippedMatchIds = class_exists(ManagedMatch::class)
                    ? ManagedMatch::where('is_covered', false)->pluck('match_id')->map(fn ($id) => (int) $id)->flip()->all()
                    : [];

                $filterCovered = function (array $matches) use ($skippedMatchIds) {
                    return array_values(array_filter($matches, function ($m) use ($skippedMatchIds) {
                        if (!is_array($m)) {
                            return false;
                        }
                        $mId = (int) ($m['match_id'] ?? $m['id'] ?? 0);
                        return !isset($skippedMatchIds[$mId]);
                    }));
                };

                // Deduplicate and re-classify matches into strict buckets: finished, live, upcoming
                $sanitized = CricketLiveApiService::sanitizeMatchBuckets($live, $upcoming, $recent);
                $classifiedLive = $sanitized['live'];
                $classifiedUpcoming = $sanitized['upcoming'];
                $classifiedRecent = $sanitized['recent'];

                $coveredLiveMatches = $cricketService->filterAllowedMatches($classifiedLive);
                $coveredUpcoming = $cricketService->filterAllowedMatches($classifiedUpcoming);
                $coveredRecent = $cricketService->filterAllowedMatches($classifiedRecent);

                $homePayload = [
                    'live' => $coveredLiveMatches,
                    'upcoming' => $coveredUpcoming,
                    'recent' => $coveredRecent,
                    'updated_at' => now()->toIso8601String(),
                    'timestamp' => time(),
                ];

                $cricketService->writeHomeToRedis($homePayload);

                // Step 4 — Smart Sleep Mode (0 Live Matches)
                if (count($coveredLiveMatches) === 0) {
                    $sleepTarget = Cache::has('active_site_visitor') ? 45 : 180;
                    $this->line('[' . now()->toDateTimeString() . "] No live matches active. Sleeping {$sleepTarget}s...");
                    Log::info("CricketRedisWorker: No live matches active. Sleeping {$sleepTarget}s...");
                    $slept = 0;
                    while ($slept < $sleepTarget) {
                        sleep(15);
                        $slept += 15;
                        if (Cache::has('active_site_visitor') && $slept >= 45) {
                            break;
                        }
                    }
                    continue;
                }

                $updatedHomeLiveById = [];

                // Step 5 — STRICT Watcher-Only Live Match Detail Sync (Quota Saver)
                foreach ($coveredLiveMatches as $baseMatch) {
                    $matchId = (int) ($baseMatch['match_id'] ?? $baseMatch['id'] ?? 0);
                    if ($matchId <= 0 || $cricketService->isSeriesSkipped($baseMatch)) {
                        continue;
                    }

                    // STRICT Watcher / Active User check:
                    // If no active visitors on site and match not watched, poll at most once every 120s
                    $hasActiveVisitors = Cache::has('active_site_visitor');
                    $isWatching = Cache::has("watching:match:{$matchId}") || Cache::has("cricket:watchers:match:{$matchId}");

                    $lastPollTs = (int) Cache::get("cricket:redis:last_poll:{$matchId}", 0);
                    $nowTs = time();
                    $secondsSinceLastPoll = $nowTs - $lastPollTs;

                    $isEco = $cricketService->isEcoModeActive();
                    $unwatchedLimit = $isEco ? 240 : 120;
                    $idleHomeLimit = $isEco ? 70 : 35;

                    if (!$isWatching && !$hasActiveVisitors) {
                        // Unwatched live match with 0 active users: poll at most once every 120s (240s in Eco)
                        if ($secondsSinceLastPoll < $unwatchedLimit) {
                            continue;
                        }
                    } elseif (!$isWatching && $hasActiveVisitors) {
                        // Users active on homepage but match not directly watched: poll at most every 35s (70s in Eco)
                        if ($secondsSinceLastPoll < $idleHomeLimit) {
                            continue;
                        }
                    }

                    // Format-wise and break-aware dynamic interval
                    $dynamicConfig = $cricketService->getDynamicTtls($matchId, $baseMatch);
                    $pollInterval = (int) ($dynamicConfig['poll_interval_ms'] / 1000);

                    // Respect Admin settings as floor if configured higher
                    $configuredInterval = match ($dynamicConfig['format']) {
                        'TEST' => LiveEngineConfig::pollIntervalTest(),
                        'ODI' => LiveEngineConfig::pollIntervalOdi(),
                        default => LiveEngineConfig::pollIntervalT20(),
                    };
                    $pollInterval = max($pollInterval, $configuredInterval);

                    if ($isWatching) {
                        // Actively watched match: poll every 8 seconds for T20/ODI (12s for TEST, 16s in Eco mode)
                        $pollInterval = $isEco ? 16 : ($dynamicConfig['format'] === 'TEST' ? min($pollInterval, 12) : 8);
                    }

                    if ($secondsSinceLastPoll < $pollInterval) {
                        continue;
                    }

                    // Mark last poll timestamp in Redis (TTL 120s)
                    Cache::put("cricket:redis:last_poll:{$matchId}", $nowTs, 120);

                    // Fetch commentary (always fresh upstream HTTP call)
                    $commRes = $cricketService->getCommentary($matchId);

                    // Fetch scorecard fresh whenever miniscore lacks innings_scores/score OR on scorecard cycle
                    $mini = is_array($commRes['miniscore'] ?? null) ? $commRes['miniscore'] : [];
                    $hasMiniScore = !empty($mini['innings_scores']) || isset($mini['score']) || isset($mini['runs']) || isset($mini['bat_team_score']);

                    $cycleCount = ($this->matchScorecardCycles[$matchId] ?? 0) + 1;
                    $this->matchScorecardCycles[$matchId] = $cycleCount;
                    $scorecardCycleInterval = $isWatching ? 2 : ($dynamicConfig['in_break'] ? 4 : 3);
                    $shouldFetchScorecard = !$hasMiniScore || ($cycleCount % $scorecardCycleInterval === 1);

                    $scorecardCacheKey = "live:match:{$matchId}:scorecard_16s";
                    $scorecardTtl = $isWatching ? max(8, $pollInterval) : 16;
                    if ($shouldFetchScorecard) {
                        $scorecardRes = $cricketService->getScorecard($matchId);
                        if (!empty($scorecardRes['innings'])) {
                            Cache::put($scorecardCacheKey, $scorecardRes, $scorecardTtl);
                        }
                    } else {
                        $scorecardRes = Cache::remember($scorecardCacheKey, $scorecardTtl, fn () => $cricketService->getScorecard($matchId));
                    }

                    // Match Facts with smart toss-aware TTL (30s when pending/empty, 24h when decided)
                    $matchFacts = $cricketService->getMatchFacts($matchId, $baseMatch);

                    // Build unified payload with server_updated_at = now()->toIso8601String()
                    $matchPayload = $cricketService->buildLiveMatchPayload(
                        $matchId,
                        $baseMatch,
                        is_array($commRes) ? $commRes : [],
                        is_array($scorecardRes) ? $scorecardRes : [],
                        is_array($matchFacts) ? $matchFacts : [],
                        $dynamicConfig
                    );

                    // Invoke SessionController tick if market rates & sessions enabled
                    if (LiveEngineConfig::isMarketRatesEnabled()) {
                        try {
                            $fancyData = $baseMatch['session'] ?? $commRes['fancy'] ?? [];
                            SessionController::recordLiveSessionTick($matchId, $fancyData, $matchPayload);
                        } catch (\Throwable $sessionEx) {
                            Log::debug("Session tick error for match {$matchId}: " . $sessionEx->getMessage());
                        }
                    }

                    // Write normalized match detail to Redis (TTL 10s for live) and short-lived live payload key
                    $cricketService->writeMatchToRedis($matchId, $matchPayload);
                    Cache::put("cricket:live_match_payload:{$matchId}", $matchPayload, 10);
                    $updatedHomeLiveById[(string) $matchId] = $matchPayload;

                    $this->line('[' . now()->toDateTimeString() . "] Synced match {$matchId} ({$matchPayload['team_a_short']} vs {$matchPayload['team_b_short']}) | Viewers: " . ($isWatching ? 'YES' : 'NO'));
                }

                // Propagate freshly synced scores back into cricket:redis:home so homepage & cards match detail latency
                if (!empty($updatedHomeLiveById)) {
                    $homePayload['live'] = array_map(function ($m) use ($updatedHomeLiveById) {
                        $mId = (string) ($m['match_id'] ?? $m['id'] ?? '');
                        if ($mId !== '' && isset($updatedHomeLiveById[$mId])) {
                            $fresh = $updatedHomeLiveById[$mId];
                            return array_merge($m, array_intersect_key($fresh, array_flip([
                                'score_a', 'score_b', 'score',
                                'team_a_scores', 'team_b_scores', 'team_a_score', 'team_b_score',
                                'team_a_over', 'team_b_over', 'over_a', 'over_b',
                                'status', 'statusText', 'status_note', 'need_run_ball', 'result',
                                'server_updated_at', 'updated_at', 'timestamp',
                            ])));
                        }
                        return $m;
                    }, $homePayload['live']);
                    $homePayload['updated_at'] = now()->toIso8601String();
                    $homePayload['timestamp'] = time();
                    $cricketService->writeHomeToRedis($homePayload);
                }

                // Sleep 2 seconds at the end of each active loop iteration
                sleep(2);
            } catch (\Throwable $e) {
                $this->error('[' . now()->toDateTimeString() . '] CricketRedisWorker exception: ' . $e->getMessage());
                Log::error('CricketRedisWorker daemon exception: ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                ]);
                sleep(5);
            }
        }
    }

    /**
     * Primary api-cricket.com sync cycle:
     * - Enforces daily quota (< 7600 / 8000)
     * - 5-second live polling when >= 1 non-skipped live match exists
     * - Zero-call smart sleep until next non-skipped match start time (minus 30m) when 0 non-skipped live matches exist
     */
    protected function runApiCricketCycle(ApiCricketService $apiCricket): int
    {
        $telemetry = ApiCricketService::getQuotaTelemetry();
        if (($telemetry['used_today'] ?? 0) >= 7600) {
            $this->warn('[' . now('Asia/Kolkata')->toDateTimeString() . "] api-cricket.com soft quota reached ({$telemetry['used_today']}/8000). Sleeping 60s...");
            Log::warning("CricketRedisWorker: api-cricket.com soft quota reached ({$telemetry['used_today']}/8000).");
            return 60;
        }

        $liveMatches = $apiCricket->getLiveScores(true);
        $coveredLiveMatches = $apiCricket->filterAllowedMatches($liveMatches);

        if (count($coveredLiveMatches) === 0) {
            $sleepSec = $apiCricket->getSecondsUntilNextActiveMatch();
            $nextMatch = ManagedMatch::where('is_covered', true)
                ->whereNotNull('start_time_ist')
                ->where('start_time_ist', '>=', now('Asia/Kolkata')->subMinutes(15))
                ->orderBy('start_time_ist', 'asc')
                ->first();
            $nextTimeStr = $nextMatch?->start_time_ist
                ? \Carbon\Carbon::parse($nextMatch->start_time_ist, 'Asia/Kolkata')->format('Y-m-d H:i')
                : 'TBD';

            $msg = "No non-skipped live matches active. Next match at {$nextTimeStr} IST — sleeping {$sleepSec}s (0 API calls)...";
            $this->line('[' . now('Asia/Kolkata')->toDateTimeString() . '] ' . $msg);
            Log::info('CricketRedisWorker: ' . $msg);

            return $sleepSec;
        }

        // Merge odds for watched live T20/ODI/International matches
        if (LiveEngineConfig::isMarketRatesEnabled()) {
            foreach ($coveredLiveMatches as $match) {
                $eventKey = (string) ($match['match_id'] ?? '');
                $format = strtoupper((string) ($match['format'] ?? ''));
                if ($eventKey === '' || !in_array($format, ['T20', 'ODI', 'TEST', 'T10'], true)) {
                    continue;
                }
                if (!Cache::has("cricket:match_watched:{$eventKey}")) {
                    continue;
                }

                $odds = $apiCricket->getMatchOdds($eventKey);
                if (!empty($odds)) {
                    $favTeam = ($odds['fav_side'] ?? '') === 'Home'
                        ? ($match['team_a_short'] ?? $match['team_a'] ?? '')
                        : ($match['team_b_short'] ?? $match['team_b'] ?? '');

                    $match['fav_team'] = $favTeam;
                    $match['min_rate'] = $odds['min_rate'];
                    $match['max_rate'] = $odds['max_rate'];
                    $match['home_decimal'] = $odds['home_decimal'];
                    $match['away_decimal'] = $odds['away_decimal'];
                    $match['draw_decimal'] = $odds['draw_decimal'];
                    $match['bookmakers'] = $odds['bookmakers'];

                    try {
                        \Illuminate\Support\Facades\Redis::setex(
                            "cricket:redis:match:{$eventKey}",
                            30,
                            json_encode($match, JSON_UNESCAPED_UNICODE)
                        );
                    } catch (\Throwable $e) {
                        // Ignore Redis write error
                    }
                }
            }
        }

        // Sync getEvents() every 5 minutes
        if (Cache::add('cricket:apicricket:events_sync_5m', 1, 300)) {
            $dateStart = now('Asia/Kolkata')->subDays(2)->format('Y-m-d');
            $dateStop = now('Asia/Kolkata')->addDays(4)->format('Y-m-d');
            $events = $apiCricket->getEvents($dateStart, $dateStop);

            foreach ($events['all'] ?? [] as $ev) {
                $matchId = (string) ($ev['match_id'] ?? '');
                if ($matchId === '') {
                    continue;
                }
                try {
                    ManagedMatch::updateOrCreate(
                        ['match_id' => $matchId],
                        [
                            'series_id' => $ev['series_id'] ?? '',
                            'series_name' => $ev['series_name'] ?? '',
                            'team_a' => $ev['team_a'] ?? '',
                            'team_b' => $ev['team_b'] ?? '',
                            'match_type' => $ev['format'] ?? 'T20',
                            'lifecycle_stage' => strtolower((string) ($ev['match_status'] ?? 'upcoming')),
                        ]
                    );
                } catch (\Throwable $e) {
                    // Ignore individual DB sync errors
                }
            }
        }

        return 5;
    }
}
