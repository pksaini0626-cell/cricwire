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
    protected $signature = 'cricket:redis-worker
        {--dry-run-restart-check : Print restart check diagnostics and exit without modifying state}
        {--dry-run-schedule : Print current schedule, idle, watcher, and next action diagnostics and exit}';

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
    public function handle(CricketLiveApiService $cricketService): int
    {
        $startedAt = microtime(true);

        if ($this->option('dry-run-restart-check')) {
            $diag = $this->evaluateGracefulRestart($startedAt);
            $this->line('would_restart=' . ($diag['would_restart'] ? 'true' : 'false'));
            $this->line('current_time_ist=' . $diag['current_time_ist']);
            $this->line('live_count=' . ($diag['live_count'] ?? 'unknown'));
            $this->line('uptime_seconds=' . $diag['uptime_seconds']);
            $this->line('memory_mb=' . $diag['memory_mb']);
            $this->line('reason=' . $diag['reason']);
            return self::SUCCESS;
        }

        if ($this->option('dry-run-schedule')) {
            $diag = $this->evaluatePollerSchedule();
            $this->line('now_ist=' . $diag['now_ist']);
            $this->line('master=' . ($diag['master'] ? 'ON' : 'OFF'));
            $this->line('in_off_window=' . ($diag['in_off_window'] ? 'true' : 'false'));
            $this->line('force_on=' . ($diag['force_on'] ? 'true' : 'false'));
            $this->line('live_count=' . $diag['live_count']);
            $this->line('watcher_count=' . $diag['watcher_count']);
            $this->line('next_action=' . $diag['next_action']);
            return self::SUCCESS;
        }

        $this->info('[' . now()->toDateTimeString() . '] Starting pure in-memory Cricket Redis Worker daemon...');
        $lastMode = null;

        while (true) {
            try {
                $restartCheck = $this->evaluateGracefulRestart($startedAt);
                if ($restartCheck['would_restart']) {
                    if ($restartCheck['reason'] === 'memory_limit_256mb') {
                        Log::warning('CricketRedisWorker: graceful memory-limit restart', [
                            'uptime' => $restartCheck['uptime_seconds'],
                            'memory_mb' => $restartCheck['memory_mb'],
                        ]);
                    } else {
                        Log::info('CricketRedisWorker: graceful nightly restart, no live match', [
                            'uptime' => $restartCheck['uptime_seconds'],
                            'memory_mb' => $restartCheck['memory_mb'],
                        ]);
                        Cache::put('cricket:worker:last_graceful_restart', now('Asia/Kolkata')->toIso8601String(), 20 * 3600);
                    }
                    sleep(2);
                    return self::SUCCESS;
                }
                // Step 1 — Evaluate Poller Mode (Master Switch, Schedule, Force ON, On-Demand Wake)
                $schedule = $this->evaluatePollerSchedule();
                $currentMode = $schedule['mode'];

                if ($lastMode !== null && $lastMode !== $currentMode) {
                    Log::info("CricketRedisWorker: mode transition {$lastMode} -> {$currentMode}", [
                        'now_ist' => $schedule['now_ist'],
                        'master' => $schedule['master'] ? 'ON' : 'OFF',
                        'in_off_window' => $schedule['in_off_window'],
                        'watcher_count' => $schedule['watcher_count'],
                    ]);
                }
                $lastMode = $currentMode;

                if ($currentMode === 'IDLE') {
                    if (!$schedule['master']) {
                        $this->line('[' . $schedule['now_ist'] . '] Poller IDLE - master OFF');
                        Log::info('CricketRedisWorker: Poller IDLE - master OFF');
                    } else {
                        $this->line('[' . $schedule['now_ist'] . '] Poller IDLE - schedule OFF window (' . $schedule['off_mode'] . ')');
                        Log::info('CricketRedisWorker: Poller IDLE - schedule OFF window (' . $schedule['off_mode'] . ')');
                    }

                    // Full OFF: 0 API calls at all. Idle: 1 heartbeat bulk API call per hour.
                    if ($schedule['off_mode'] === 'idle' && Cache::add('cricket:poller:idle_heartbeat', 1, 3600)) {
                        if (config('services.cricketapi.provider') === 'api-cricket.com') {
                            app(ApiCricketService::class)->getLiveScores(true);
                        }
                    }

                    $this->sleepWithWakeCheck(3600);
                    continue;
                }

                if ($currentMode === 'WAKE') {
                    Log::info('CricketRedisWorker: Idle -> Wake (active watchers detected)');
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
            $sleepSec = LiveEngineConfig::idleCheckIntervalMinutes() * 60;
            $msg = "No live matches active. Single Idle Check — sleeping {$sleepSec}s...";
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

        return LiveEngineConfig::singleLiveIntervalSeconds();
    }

    /**
     * Evaluate current poller schedule, master switch, force-on override, and on-demand wake state.
     *
     * @return array{now_ist: string, master: bool, in_off_window: bool, force_on: bool, off_mode: string, live_count: int, watcher_count: int, mode: string, next_action: string}
     */
    protected function evaluatePollerSchedule(): array
    {
        $nowIst = now('Asia/Kolkata');

        try {
            $master = LiveEngineConfig::isEnabled();
            $inOffWindow = LiveEngineConfig::isInOffWindow($nowIst);
            $forceOn = LiveEngineConfig::isForceOnActive();
            $offMode = LiveEngineConfig::scheduleOffMode();
            $liveInterval = LiveEngineConfig::singleLiveIntervalSeconds();
            $idleIntervalSec = LiveEngineConfig::idleCheckIntervalMinutes() * 60;
        } catch (\Throwable $e) {
            // Fallback to Normal mode 10s if settings/Redis cannot be read
            return [
                'now_ist' => $nowIst->toDateTimeString(),
                'master' => true,
                'in_off_window' => false,
                'force_on' => false,
                'off_mode' => 'idle',
                'live_count' => 0,
                'watcher_count' => 0,
                'mode' => 'NORMAL',
                'next_action' => 'POLL 10s',
            ];
        }

        $liveMatches = $this->getLiveMatchesFromCache();
        $liveCount = is_array($liveMatches) ? count($liveMatches) : 0;
        $hasWatchers = $this->hasWatchers();

        // Force ON overrides Schedule OFF only, NOT Master OFF.
        $shouldIdle = !$master || ($inOffWindow && !$forceOn);

        if ($shouldIdle && $hasWatchers) {
            return [
                'now_ist' => $nowIst->toDateTimeString(),
                'master' => $master,
                'in_off_window' => $inOffWindow,
                'force_on' => $forceOn,
                'off_mode' => $offMode,
                'live_count' => $liveCount,
                'watcher_count' => 1,
                'mode' => 'WAKE',
                'next_action' => 'WAKE',
            ];
        }

        if ($shouldIdle) {
            return [
                'now_ist' => $nowIst->toDateTimeString(),
                'master' => $master,
                'in_off_window' => $inOffWindow,
                'force_on' => $forceOn,
                'off_mode' => $offMode,
                'live_count' => $liveCount,
                'watcher_count' => 0,
                'mode' => 'IDLE',
                'next_action' => $offMode === 'full_off' ? 'FULL_OFF 3600s' : 'IDLE 3600s',
            ];
        }

        $nextSec = $liveCount > 0 ? $liveInterval : $idleIntervalSec;

        return [
            'now_ist' => $nowIst->toDateTimeString(),
            'master' => $master,
            'in_off_window' => $inOffWindow,
            'force_on' => $forceOn,
            'off_mode' => $offMode,
            'live_count' => $liveCount,
            'watcher_count' => $hasWatchers ? 1 : 0,
            'mode' => 'NORMAL',
            'next_action' => "POLL {$nextSec}s",
        ];
    }

    /**
     * Check if any match currently has active watcher keys in Redis using non-blocking SCAN.
     */
    protected function hasWatchers(): bool
    {
        try {
            $redisPrefix = (string) config('database.redis.options.prefix', '');
            $cachePrefix = (string) config('cache.prefix', '');
            $basePatterns = ['watching:match:*', 'cricket:watchers:match:*', 'cricket:match_watched:*'];
            $redis = \Illuminate\Support\Facades\Redis::connection('cache');

            foreach ($basePatterns as $base) {
                $pattern = $redisPrefix . $cachePrefix . $base;
                $cursor = '0';
                do {
                    $result = $redis->scan($cursor, ['match' => $pattern, 'count' => 20]);
                    if (!is_array($result) || count($result) < 2) {
                        break;
                    }
                    $cursor = (string) $result[0];
                    $keys = $result[1] ?? [];
                    if (is_array($keys) && count($keys) > 0) {
                        return true;
                    }
                } while ($cursor !== '0' && $cursor !== '');
            }
        } catch (\Throwable $e) {
            return false;
        }

        return false;
    }

    /**
     * Sleep in 10-second chunks so on-demand user wake, Force ON, or OFF window end takes effect within 10-15s.
     */
    protected function sleepWithWakeCheck(int $totalSeconds): void
    {
        $elapsed = 0;
        while ($elapsed < $totalSeconds) {
            sleep(10);
            $elapsed += 10;

            if ($this->hasWatchers()) {
                break;
            }

            try {
                $master = LiveEngineConfig::isEnabled();
                if ($master && (!LiveEngineConfig::isInOffWindow() || LiveEngineConfig::isForceOnActive())) {
                    break;
                }
            } catch (\Throwable $e) {
                break;
            }
        }
    }

    /**
     * Evaluate whether the worker should gracefully exit (code 0) for Supervisor auto-restart.
     *
     * @return array{would_restart: bool, current_time_ist: string, live_count: int|null, uptime_seconds: float, memory_mb: float, reason: string}
     */
    protected function evaluateGracefulRestart(float $startedAt): array
    {
        $nowIst = now('Asia/Kolkata');
        $timeHm = $nowIst->format('H:i');
        $uptimeSeconds = round(max(0.0, microtime(true) - $startedAt), 1);
        $memoryBytes = memory_get_usage(true);
        $memoryMb = round($memoryBytes / (1024 * 1024), 2);

        $liveMatches = $this->getLiveMatchesFromCache();
        $liveCount = $liveMatches !== null ? count($liveMatches) : null;

        $base = [
            'would_restart' => false,
            'current_time_ist' => $nowIst->toIso8601String(),
            'live_count' => $liveCount,
            'uptime_seconds' => $uptimeSeconds,
            'memory_mb' => $memoryMb,
        ];

        // Fallback: > 256 MB at ANY time, unless a live match is in last 2 overs / close finish
        if ($memoryBytes > 256 * 1024 * 1024) {
            if ($liveMatches !== null && $this->hasCloseFinishMatch($liveMatches)) {
                return $base + ['reason' => 'memory_over_256mb_but_close_finish'];
            }
            return array_merge($base, [
                'would_restart' => true,
                'reason' => 'memory_limit_256mb',
            ]);
        }

        // Nightly window: 03:30 - 04:30 IST
        if ($timeHm < '03:30' || $timeHm > '04:30') {
            return $base + ['reason' => 'outside_nightly_window'];
        }

        // If Redis/Cache is down or live status cannot be determined, do NOT restart
        if ($liveMatches === null) {
            return $base + ['reason' => 'live_status_unavailable'];
        }

        if ($liveCount > 0 || $this->hasWatchedMatches()) {
            return $base + ['reason' => 'live_or_watched_match_active'];
        }

        if ($uptimeSeconds <= 12 * 3600 && $memoryBytes <= 200 * 1024 * 1024) {
            return $base + ['reason' => 'uptime_and_memory_below_threshold'];
        }

        try {
            if (Cache::has('cricket:worker:last_graceful_restart')) {
                return $base + ['reason' => 'cooldown_active'];
            }
        } catch (\Throwable $e) {
            return $base + ['reason' => 'cache_unavailable'];
        }

        return array_merge($base, [
            'would_restart' => true,
            'reason' => 'nightly_graceful_restart',
        ]);
    }

    /**
     * Read live matches from existing Redis/Cache keys without calling upstream API or DB.
     * Returns null if Redis/Cache is unavailable or state cannot be determined.
     */
    protected function getLiveMatchesFromCache(): ?array
    {
        try {
            $home = Cache::get('cricket:redis:home');
            if (!is_array($home) || !array_key_exists('live', $home) || !is_array($home['live'])) {
                return null;
            }
            return $home['live'];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Check if any match currently has active watcher keys in Redis.
     */
    protected function hasWatchedMatches(): bool
    {
        try {
            $patterns = ['watching:match:*', 'cricket:watchers:match:*', 'cricket:match_watched:*'];
            foreach ($patterns as $pattern) {
                $keys = \Illuminate\Support\Facades\Redis::keys($pattern);
                if (!empty($keys)) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            // If Redis keys() fails, rely on live_count check
        }

        return false;
    }

    /**
     * Detect if any live match is in the last 2 overs or a close finish.
     */
    protected function hasCloseFinishMatch(array $liveMatches): bool
    {
        foreach ($liveMatches as $match) {
            if (!is_array($match)) {
                continue;
            }

            $format = strtoupper((string) ($match['format'] ?? $match['match_type'] ?? ''));
            $maxOvers = match ($format) {
                'T10' => 10.0,
                'T20', 'T20I' => 20.0,
                'ODI' => 50.0,
                default => 0.0,
            };

            if ($maxOvers > 0.0) {
                foreach (['team_a_over', 'team_b_over', 'over_a', 'over_b', 'overs'] as $field) {
                    $over = (float) ($match[$field] ?? 0);
                    if ($over >= ($maxOvers - 2.0) && $over <= $maxOvers) {
                        return true;
                    }
                }
            }

            $needText = strtolower((string) ($match['need_run_ball'] ?? $match['status_note'] ?? ''));
            if ($needText !== '' && preg_match('/(\d+)\s+runs?\s+in\s+(\d+)\s+balls?/i', $needText, $m)) {
                if ((int) $m[1] <= 24 || (int) $m[2] <= 12) {
                    return true;
                }
            }
        }

        return false;
    }
}
