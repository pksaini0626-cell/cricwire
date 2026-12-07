<?php

namespace App\Services\Cricket;

use App\Models\FinishedMatch;
use App\Models\ManagedMatch;
use App\Models\SkippedSeries;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

class ApiCricketService
{
    private const DAILY_SOFT_CAP = 7600;
    private const DAILY_HARD_CAP = 8000;

    private string $baseUrl;
    private string $apiKey;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.cricketapi.base_url', 'https://apiv2.api-cricket.com/cricket'), '/');
        $this->apiKey = (string) config('services.cricketapi.key', '');
    }

    /**
     * Single bulk source of truth: fetches all events for the active date window in ONE API call.
     * Cached in Redis for 300s under cricket:v2:bulk:events:{dateStart}:{dateStop}.
     */
    private function getBulkEvents(bool $forceRefresh = false, ?string $dateStart = null, ?string $dateStop = null): array
    {
        $dateStart = $dateStart ?: now('Asia/Kolkata')->subDay()->format('Y-m-d');
        $dateStop = $dateStop ?: now('Asia/Kolkata')->addDays(7)->format('Y-m-d');
        $bulkKey = "cricket:v2:bulk:events:{$dateStart}:{$dateStop}";

        if (!$forceRefresh) {
            $cached = $this->redisGetJson($bulkKey);
            if ($cached !== null && isset($cached['matches']) && is_array($cached['matches'])) {
                return $cached;
            }
        }

        $bulk = ['fetched_at' => 0, 'matches' => [], 'all' => []];

        try {
            $lock = Cache::lock('lock:apicricket:bulk', 8);
            $lock->block(5, function () use ($forceRefresh, $dateStart, $dateStop, $bulkKey, &$bulk) {
                $recheck = $this->redisGetJson($bulkKey);
                if (!$forceRefresh && $recheck !== null && isset($recheck['matches']) && is_array($recheck['matches'])) {
                    $bulk = $recheck;
                    return;
                }
                if ($forceRefresh && $recheck !== null && (time() - (int) ($recheck['fetched_at'] ?? 0)) <= 2) {
                    $bulk = $recheck;
                    return;
                }

                $response = $this->request('get_events', [
                    'date_start' => $dateStart,
                    'date_stop' => $dateStop,
                ]);

                if ($response === null) {
                    $bulk = $recheck ?? $bulk;
                    return;
                }

                $rawList = is_array($response['result'] ?? null) ? $response['result'] : [];
                $matches = [];
                $all = [];

                foreach ($rawList as $raw) {
                    if (!is_array($raw) || empty($raw['event_key'])) {
                        continue;
                    }
                    if (strcasecmp(trim((string) ($raw['event_status'] ?? '')), 'Not covered Live') === 0) {
                        continue;
                    }
                    $item = $this->normalizeEvent($raw, 'full');
                    $id = (string) $item['match_id'];
                    $matches[$id] = $item;
                    $all[] = $item;
                }

                $bulk = [
                    'fetched_at' => time(),
                    'matches' => $matches,
                    'all' => $all,
                ];

                $this->redisSetJson($bulkKey, $bulk, 300);
            });
        } catch (\Throwable $e) {
            Log::warning('ApiCricketService::getBulkEvents lock/fetch failed: ' . $e->getMessage());
            $stale = $this->redisGetJson($bulkKey);
            if ($stale !== null && isset($stale['matches'])) {
                return $stale;
            }
        }

        return $bulk;
    }

    /**
     * Get all live matches derived from the single bulk get_events call.
     * Respects 4s freshness via bulk lock; caches derived live slice in cricket:v2:live_matches (TTL 4s).
     */
    public function getLiveScores(bool $forceRefresh = false): array
    {
        $cacheKey = 'cricket:v2:live_matches';

        $bulk = $this->getBulkEvents(false);
        $age = time() - (int) ($bulk['fetched_at'] ?? 0);

        if ($forceRefresh || $age > 4) {
            $bulk = $this->getBulkEvents(true);
        }

        $normalized = [];
        foreach (($bulk['all'] ?? []) as $item) {
            if (!MatchStateNormalizer::isLiveStatus($item['match_status'] ?? '')) {
                continue;
            }
            $normalized[] = $item;
        }

        $this->redisSetJson($cacheKey, $normalized, 4);

        return $normalized;
    }

    /**
     * Get events for a date range (from bulk cache, TTL 300s) and partition into live, upcoming, and recent.
     * Respects Admin ManagedMatch (is_covered) and SkippedSeries filters.
     */
    public function getEvents(string $dateStart, string $dateStop, ?string $eventKey = null): array
    {
        $bulk = $this->getBulkEvents(false, $dateStart, $dateStop);

        if ($eventKey !== null) {
            $keyStr = (string) $eventKey;
            $item = $bulk['matches'][$keyStr] ?? null;
            if ($item === null) {
                $bulk = $this->getBulkEvents(true, $dateStart, $dateStop);
                $item = $bulk['matches'][$keyStr] ?? null;
            }

            if ($item === null) {
                return ['live' => [], 'upcoming' => [], 'recent' => [], 'all' => []];
            }

            $live = MatchStateNormalizer::isLiveStatus($item['match_status'] ?? '') ? [$item] : [];
            $recent = ($item['match_status'] ?? '') === 'Finished' ? [$item] : [];
            $upcoming = (empty($live) && empty($recent)) ? [$item] : [];

            return [
                'live' => $live,
                'upcoming' => $upcoming,
                'recent' => $recent,
                'all' => [$item],
            ];
        }

        $uncoveredIds = $this->getUncoveredMatchIds();
        $skippedLookup = $this->getSkippedSeriesLookup();

        $live = [];
        $upcoming = [];
        $recent = [];
        $all = [];

        foreach (($bulk['all'] ?? []) as $item) {
            $matchId = (string) ($item['match_id'] ?? '');
            if ($matchId === '' || isset($uncoveredIds[$matchId])) {
                continue;
            }
            if ($this->isSeriesSkipped((string) ($item['series_name'] ?? ''), $skippedLookup)) {
                continue;
            }

            $all[] = $item;

            if (MatchStateNormalizer::isLiveStatus($item['match_status'] ?? '')) {
                $live[] = $item;
            } elseif (($item['match_status'] ?? '') === 'Finished') {
                $recent[] = $item;
            } else {
                $upcoming[] = $item;
            }
        }

        return [
            'live' => $live,
            'upcoming' => $upcoming,
            'recent' => $recent,
            'all' => $all,
        ];
    }

    /**
     * Single-source Match Detail loader:
     * A) Redis Fast Path (cricket:redis:match:{eventKey})
     * B) DB Archive Path (FinishedMatch)
     * C) On-Demand Fallback with atomic lock (1 API call max)
     */
    public function getMatchDetail(string|int $eventKey): array
    {
        $keyStr = (string) $eventKey;
        $matchCacheKey = "cricket:v2:match:{$keyStr}";

        // Step A: Redis Fast Path (only if full detail is cached, i.e., has 'mode' => 'full')
        $cached = $this->redisGetJson($matchCacheKey);
        if ($cached !== null && !empty($cached['match_id']) && ($cached['mode'] ?? '') === 'full') {
            return $this->hydrateCachedOdds($cached, $keyStr);
        }

        // Step B: DB Archive Path for Completed Matches
        try {
            $archived = FinishedMatch::where('match_id', $keyStr)->first();
            if ($archived) {
                $stored = is_array($archived->match_data) && !empty($archived->match_data)
                    ? $archived->match_data
                    : $archived->match_json;
                if (is_array($stored) && !empty($stored)) {
                    return $this->hydrateCachedOdds($stored, $keyStr);
                }
            }
        } catch (\Throwable $e) {
            Log::warning("ApiCricketService::getMatchDetail DB lookup failed for {$keyStr}: " . $e->getMessage());
        }

        // Step C: Bulk Cache Lookup (with 1 forced bulk refresh if missing)
        $bulk = $this->getBulkEvents(false);
        $normalized = $bulk['matches'][$keyStr] ?? [];

        if (empty($normalized)) {
            $bulk = $this->getBulkEvents(true);
            $normalized = $bulk['matches'][$keyStr] ?? [];
        }

        if (!empty($normalized)) {
            $status = $normalized['match_status'] ?? '';
            $ttl = MatchStateNormalizer::isLiveStatus($status) ? 15 : ($status === 'Finished' ? 3600 : 300);
            $this->redisSetJson($matchCacheKey, $normalized, $ttl);

            if ($status === 'Finished') {
                try {
                    FinishedMatch::updateOrCreate(
                        ['match_id' => $keyStr],
                        [
                            'series_name' => $normalized['series_name'] ?? '',
                            'team_a' => $normalized['team_a'] ?? '',
                            'team_b' => $normalized['team_b'] ?? '',
                            'result' => $normalized['match_result'] ?? '',
                            'match_data' => $normalized,
                        ]
                    );
                } catch (\Throwable $e) {
                    // Ignore archive write error
                }
            }
        }

        return !empty($normalized) ? $this->hydrateCachedOdds($normalized, $keyStr) : [];
    }

    private function hydrateCachedOdds(array $match, string $keyStr): array
    {
        $odds = $this->redisGetJson("cricket:v2:odds:{$keyStr}");
        if (!empty($odds)) {
            $favTeam = ($odds['fav_side'] ?? '') === 'Home'
                ? ($match['team_a_short'] ?? $match['team_a'] ?? '')
                : ($match['team_b_short'] ?? $match['team_b'] ?? '');
            $match['fav_team'] = $favTeam;
            $match['min_rate'] = $odds['min_rate'] ?? null;
            $match['max_rate'] = $odds['max_rate'] ?? null;
            $match['home_decimal'] = $odds['home_decimal'] ?? null;
            $match['away_decimal'] = $odds['away_decimal'] ?? null;
            $match['draw_decimal'] = $odds['draw_decimal'] ?? null;
            $match['bookmakers'] = $odds['bookmakers'] ?? [];
        }

        if (($match['is_live'] ?? false) === true && \App\Helpers\SystemSetting::isMarketRatesEnabled()) {
            $match['win_probability'] = $this->getWinProbability($keyStr);
        } else {
            $match['win_probability'] = ['available' => false];
        }

        return $match;
    }

    /**
     * Get sanitized real-time win probability (%) for a live match.
     * Cached in Redis for 10 seconds under cricket:redis:win_prob:{eventKey}.
     */
    public function getWinProbability(string|int $eventKey): array
    {
        if (!\App\Helpers\SystemSetting::isMarketRatesEnabled()) {
            return ['available' => false];
        }

        $todayKey = 'apicricket:calls:' . now('Asia/Kolkata')->format('Y-m-d');
        $dailyCalls = (int) (Redis::get($todayKey) ?? 0);
        if ($dailyCalls >= 7600) {
            return ['available' => false];
        }

        $keyStr = (string) $eventKey;
        $cacheKey = "cricket:redis:win_prob:{$keyStr}";

        $cached = $this->redisGetJson($cacheKey);
        if (is_array($cached) && array_key_exists('available', $cached)) {
            return $cached;
        }

        $lock = \Illuminate\Support\Facades\Cache::lock("lock:win_prob:{$keyStr}", 5);
        if (!$lock->get()) {
            $retryCached = $this->redisGetJson($cacheKey);
            return (is_array($retryCached) && array_key_exists('available', $retryCached))
                ? $retryCached
                : ['available' => false];
        }

        try {
            $cached = $this->redisGetJson($cacheKey);
            if (is_array($cached) && array_key_exists('available', $cached)) {
                return $cached;
            }

            $response = $this->request('get_odds', ['event_key' => $keyStr]);
            $result = $response['result'] ?? null;

            if (!is_array($result) || empty($result[$keyStr]) || !is_array($result[$keyStr])) {
                $unavailable = ['available' => false];
                $this->redisSetJson($cacheKey, $unavailable, 15);
                return $unavailable;
            }

            $payload = $this->calculateWinProbabilityFromOdds($result[$keyStr]);
            $now = time();
            $istTime = \Carbon\Carbon::createFromTimestamp($now, 'Asia/Kolkata')->format('H:i:s') . ' IST';

            // Extract raw home/away prices for logging & unchanged-odds detection
            $market = $result[$keyStr]['Home/Away'] ?? ($result[$keyStr]['3Way Result'] ?? []);
            $rawHome = is_array($market['Home'] ?? null) ? reset($market['Home']) : null;
            $rawAway = is_array($market['Away'] ?? null) ? reset($market['Away']) : null;

            // Track how long provider odds have remained identical
            $trackKey = "cricket:redis:win_prob_track:{$keyStr}";
            $prevTrack = $this->redisGetJson($trackKey);
            $sig = "{$rawHome}|{$rawAway}|" . ($payload['home_pct'] ?? '') . '|' . ($payload['away_pct'] ?? '');
            $unchangedSince = (is_array($prevTrack) && ($prevTrack['sig'] ?? '') === $sig)
                ? (int) ($prevTrack['since'] ?? $now)
                : $now;
            $this->redisSetJson($trackKey, ['sig' => $sig, 'since' => $unchangedSince], 900);

            $payload['updated_at'] = now('Asia/Kolkata')->format('h:i:s A');
            $payload['fetched_at'] = $now;
            $payload['fetched_at_ist'] = $istTime;
            $payload['stale_provider'] = ($now - $unchangedSince) > 300;

            \Illuminate\Support\Facades\Log::info('apicricket.get_odds', [
                'match_id' => $keyStr,
                'fetched_at' => $istTime,
                'raw_home_price' => $rawHome,
                'raw_away_price' => $rawAway,
                'calculated_home_pct' => $payload['home_pct'] ?? null,
                'calculated_away_pct' => $payload['away_pct'] ?? null,
            ]);

            $this->redisSetJson($cacheKey, $payload, 10);

            return $payload;
        } finally {
            $lock->release();
        }
    }

    /**
     * Convert raw get_odds market data into normalized win probability percentages.
     */
    public function calculateWinProbabilityFromOdds(array $eventOdds): array
    {
        $isThreeWay = false;
        $market = $eventOdds['Home/Away'] ?? null;

        if (!is_array($market) || empty($market)) {
            $market = $eventOdds['3Way Result'] ?? null;
            $isThreeWay = true;
        }

        if (!is_array($market) || empty($market)) {
            return ['available' => false];
        }

        $homeMap = is_array($market['Home'] ?? null) ? $market['Home'] : [];
        $awayMap = is_array($market['Away'] ?? null) ? $market['Away'] : [];
        $drawMap = is_array($market['Draw'] ?? null) ? $market['Draw'] : [];

        $preferredBookies = ['bet365', '1xbet', 'Unibet', 'Betway', 'Pinnacle', 'Marathonbet'];
        $homeAvg = null;
        $awayAvg = null;
        $drawAvg = null;

        foreach ($preferredBookies as $bookie) {
            $h = isset($homeMap[$bookie]) && is_numeric($homeMap[$bookie]) ? (float) $homeMap[$bookie] : null;
            $a = isset($awayMap[$bookie]) && is_numeric($awayMap[$bookie]) ? (float) $awayMap[$bookie] : null;
            $d = isset($drawMap[$bookie]) && is_numeric($drawMap[$bookie]) ? (float) $drawMap[$bookie] : null;
            if ($h !== null && $h > 1.0 && $a !== null && $a > 1.0 && (!$isThreeWay || ($d !== null && $d > 1.0))) {
                $homeAvg = $h;
                $awayAvg = $a;
                $drawAvg = $d;
                break;
            }
        }

        if ($homeAvg === null || $awayAvg === null) {
            $avgPrice = static function (array $map): ?float {
                $valid = [];
                foreach ($map as $price) {
                    if (is_numeric($price) && (float) $price > 1.0) {
                        $valid[] = (float) $price;
                    }
                }
                if (empty($valid)) {
                    return null;
                }
                return array_sum($valid) / count($valid);
            };

            $homeAvg = $avgPrice($homeMap);
            $awayAvg = $avgPrice($awayMap);
            if ($isThreeWay) {
                $drawAvg = $avgPrice($drawMap);
            }
        }

        if ($homeAvg === null || $awayAvg === null) {
            return ['available' => false];
        }

        $rawHome = 1.0 / $homeAvg;
        $rawAway = 1.0 / $awayAvg;

        if ($isThreeWay) {
            if ($drawAvg === null) {
                return ['available' => false];
            }
            $rawDraw = 1.0 / $drawAvg;
            $total = $rawHome + $rawDraw + $rawAway;
            if ($total <= 0) {
                return ['available' => false];
            }

            $homePct = (int) round(($rawHome / $total) * 100);
            $drawPct = (int) round(($rawDraw / $total) * 100);
            $awayPct = max(0, 100 - $homePct - $drawPct);
        } else {
            $total = $rawHome + $rawAway;
            if ($total <= 0) {
                return ['available' => false];
            }

            $homePct = (int) round(($rawHome / $total) * 100);
            $awayPct = 100 - $homePct;
            $drawPct = null;
        }

        return [
            'available' => true,
            'home_pct' => $homePct,
            'draw_pct' => $drawPct,
            'away_pct' => $awayPct,
            'home_odds' => $homeAvg,
            'away_odds' => $awayAvg,
            'updated_at' => now('Asia/Kolkata')->format('h:i:s A'),
        ];
    }

    /**
     * Get match odds (cached 15s in Redis cricket:redis:odds:{eventKey}).
     * Converts decimal odds < 2.00 into Indian Back/Lay rate pills.
     */
    public function getMatchOdds(string|int $eventKey): array
    {
        $keyStr = (string) $eventKey;
        $cacheKey = "cricket:redis:odds:{$keyStr}";

        $cached = $this->redisGetJson($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $response = $this->request('get_odds', ['event_key' => $keyStr]);
        $result = $response['result'] ?? null;

        if (!is_array($result) || empty($result[$keyStr]) || !is_array($result[$keyStr])) {
            return [];
        }

        $eventOdds = $result[$keyStr];
        $market = $eventOdds['Home/Away'] ?? ($eventOdds['3Way Result'] ?? null);

        if (!is_array($market) || empty($market)) {
            return [];
        }

        $homeMap = is_array($market['Home'] ?? null) ? $market['Home'] : [];
        $awayMap = is_array($market['Away'] ?? null) ? $market['Away'] : [];
        $drawMap = is_array($market['Draw'] ?? null) ? $market['Draw'] : [];

        $preferredBookies = ['bet365', '1xbet', 'Unibet', 'Betway', 'Pinnacle', 'Marathonbet'];
        $homeDecimal = null;
        $awayDecimal = null;
        $drawDecimal = null;
        $bookmakers = [];

        foreach ($homeMap as $bookie => $odd) {
            $h = is_numeric($odd) ? (float) $odd : null;
            $a = isset($awayMap[$bookie]) && is_numeric($awayMap[$bookie]) ? (float) $awayMap[$bookie] : null;
            $d = isset($drawMap[$bookie]) && is_numeric($drawMap[$bookie]) ? (float) $drawMap[$bookie] : null;

            if ($h !== null && $a !== null) {
                $bookmakers[$bookie] = [
                    'home' => $h,
                    'away' => $a,
                    'draw' => $d,
                ];
            }
        }

        foreach ($preferredBookies as $bookie) {
            if (isset($bookmakers[$bookie])) {
                $homeDecimal = $bookmakers[$bookie]['home'];
                $awayDecimal = $bookmakers[$bookie]['away'];
                $drawDecimal = $bookmakers[$bookie]['draw'];
                break;
            }
        }

        if ($homeDecimal === null && !empty($bookmakers)) {
            $first = reset($bookmakers);
            $homeDecimal = $first['home'];
            $awayDecimal = $first['away'];
            $drawDecimal = $first['draw'];
        }

        if ($homeDecimal === null || $awayDecimal === null) {
            return [];
        }

        $favSide = $homeDecimal <= $awayDecimal ? 'Home' : 'Away';
        $favOdds = min($homeDecimal, $awayDecimal);

        $homeOddsList = array_column($bookmakers, 'home');
        $awayOddsList = array_column($bookmakers, 'away');
        $avgHome = !empty($homeOddsList) ? array_sum($homeOddsList) / count($homeOddsList) : $homeDecimal;
        $avgAway = !empty($awayOddsList) ? array_sum($awayOddsList) / count($awayOddsList) : $awayDecimal;

        $minRate = null;
        $maxRate = null;
        if ($avgHome > 0 && $avgAway > 0) {
            $rawHome = 1 / $avgHome;
            $rawAway = 1 / $avgAway;
            $trueFavProb = max($rawHome, $rawAway) / ($rawHome + $rawAway);
            $fairExchangeOdds = $trueFavProb > 0 ? (1 / $trueFavProb) : min($avgHome, $avgAway);

            if ($fairExchangeOdds > 1.0 && $fairExchangeOdds < 2.0) {
                $minRate = (int) round(($fairExchangeOdds - 1) * 100);
                $maxRate = $minRate + 2;
            }
        }

        $parsed = [
            'fav_side' => $favSide,
            'fav_odds' => $favOdds,
            'min_rate' => $minRate,
            'max_rate' => $maxRate,
            'home_decimal' => $homeDecimal,
            'away_decimal' => $awayDecimal,
            'draw_decimal' => $drawDecimal,
            'bookmakers' => $bookmakers,
        ];

        $this->redisSetJson($cacheKey, $parsed, 15);

        return $parsed;
    }

    /**
     * Get league standings (cached 1800s in Redis) and unwrap result.total.
     */
    public function getStandings(string|int $leagueKey): array
    {
        $keyStr = (string) $leagueKey;
        $cacheKey = "cricket:redis:standings:{$keyStr}";

        $cached = $this->redisGetJson($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $response = $this->request('get_standings', ['league_key' => $keyStr]);
        $total = $response['result']['total'] ?? [];
        if (!is_array($total)) {
            $total = [];
        }

        $this->redisSetJson($cacheKey, $total, 1800);

        return $total;
    }

    /**
     * Strict normalization adapter into unified cricwire.in structure.
     */
    public function normalizeEvent(array $raw, string $mode = 'full'): array
    {
        $matchId = (string) ($raw['event_key'] ?? '');
        $seriesName = trim((string) ($raw['league_name'] ?? ''));
        $seriesId = (string) ($raw['league_key'] ?? '');
        $matchDesc = trim((string) (($raw['event_status_info'] ?? '') ?: ($raw['league_round'] ?? '') ?: ($raw['event_type'] ?? '')));
        $format = $this->normalizeFormat((string) ($raw['event_type'] ?? ''));

        $startTimeIst = $this->parseIstTime(
            (string) ($raw['event_date_start'] ?? ''),
            (string) ($raw['event_time'] ?? '')
        );
        $rawDateStart = trim((string) ($raw['event_date_start'] ?? ''));
        $rawDateStop = trim((string) ($raw['event_date_stop'] ?? ''));
        $rawTime = trim((string) ($raw['event_time'] ?? ''));

        $matchDate = '';
        $matchTime = '';
        if ($rawDateStart !== '') {
            try {
                $dtStart = Carbon::parse($rawTime !== '' ? "{$rawDateStart} {$rawTime}" : "{$rawDateStart} 00:00", 'UTC')
                    ->setTimezone('Asia/Kolkata');
                $matchDate = $dtStart->format('d M Y');
                if ($rawDateStop !== '' && $rawDateStop !== $rawDateStart) {
                    $dtStop = Carbon::parse($rawDateStop, 'UTC')->setTimezone('Asia/Kolkata');
                    $matchDate .= ' - ' . $dtStop->format('d M Y');
                }
                if ($rawTime !== '') {
                    $matchTime = $dtStart->format('h:i A') . ' IST';
                }
            } catch (\Throwable $e) {
                $matchDate = $rawDateStart;
                $matchTime = $rawTime;
            }
        }

        $teamA = trim((string) ($raw['event_home_team'] ?? ''));
        $teamB = trim((string) ($raw['event_away_team'] ?? ''));

        $scorecardRaw = is_array($raw['scorecard'] ?? null) ? $raw['scorecard'] : [];
        $extraRaw = is_array($raw['extra'] ?? null) ? $raw['extra'] : [];
        $wicketsRaw = is_array($raw['wickets'] ?? null) ? $raw['wickets'] : [];
        $commentsRaw = is_array($raw['comments'] ?? null) ? $raw['comments'] : [];
        $lineupsRaw = is_array($raw['lineups'] ?? null) ? $raw['lineups'] : [];

        $matchStatus = $this->determineMatchStatus($raw);
        $isLive = MatchStateNormalizer::isLiveStatus($matchStatus);

        $scoreA = trim((string) ($raw['event_home_final_result'] ?? ''));
        $scoreB = trim((string) ($raw['event_away_final_result'] ?? ''));

        if ($scoreA === '' && $teamA !== '' && ($isLive || $matchStatus === 'Finished')) {
            $scoreA = $this->deriveScoreFromExtra($teamA, $extraRaw);
        }
        if ($scoreB === '' && $teamB !== '' && ($isLive || $matchStatus === 'Finished')) {
            $scoreB = $this->deriveScoreFromExtra($teamB, $extraRaw);
        }

        $scoreAInnings = $scoreA !== '' ? array_values(array_filter(array_map('trim', explode(' & ', $scoreA)))) : [];
        $scoreBInnings = $scoreB !== '' ? array_values(array_filter(array_map('trim', explode(' & ', $scoreB)))) : [];

        $statusNote = trim((string) (($raw['event_status_info'] ?? '') ?: ($raw['event_status'] ?? '')));

        $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        $base = [
            'mode' => $mode,
            'match_id' => $matchId,
            'series_name' => $seriesName,
            'series_id' => $seriesId,
            'league_season' => trim((string) ($raw['league_season'] ?? '')),
            'league_round' => trim((string) ($raw['league_round'] ?? '')),
            'match_desc' => $matchDesc,
            'format' => $format,
            'match_date' => $matchDate,
            'match_time' => $matchTime,
            'start_time_ist' => $startTimeIst,
            'team_a' => $teamA,
            'home_team_key' => (string) ($raw['home_team_key'] ?? ''),
            'team_a_short' => $this->makeShortCode($teamA),
            'team_a_img' => (string) ($raw['event_home_team_logo'] ?? ''),
            'team_b' => $teamB,
            'away_team_key' => (string) ($raw['away_team_key'] ?? ''),
            'team_b_short' => $this->makeShortCode($teamB),
            'team_b_img' => (string) ($raw['event_away_team_logo'] ?? ''),
            'event_service_home' => (string) ($raw['event_service_home'] ?? ''),
            'event_service_away' => (string) ($raw['event_service_away'] ?? ''),
            'score_a' => $scoreA,
            'score_a_innings' => $scoreAInnings,
            'score_b' => $scoreB,
            'score_b_innings' => $scoreBInnings,
            'home_rr' => (string) ($raw['event_home_rr'] ?? ''),
            'away_rr' => (string) ($raw['event_away_rr'] ?? ''),
            'event_home_rr' => (string) ($raw['event_home_rr'] ?? ''),
            'event_away_rr' => (string) ($raw['event_away_rr'] ?? ''),
            'match_status' => $matchStatus,
            'is_live' => $isLive,
            'result' => $matchResult,
            'status_note' => $statusNote,
            'event_status_info' => $statusNote,
            'toss' => trim((string) ($raw['event_toss'] ?? '')),
            'venue' => trim((string) ($raw['event_stadium'] ?? '')) ?: 'Not provided',
            'man_of_match' => trim((string) ($raw['event_man_of_match'] ?? '')),
            'event_man_of_match' => trim((string) ($raw['event_man_of_match'] ?? '')),
            'event_status' => $eventStatus,
            'event_live' => (string) ($raw['event_live'] ?? '0'),
            'extra' => $extraRaw,
            'current_innings_no' => count($scorecardRaw),
        ];

        if ($mode === 'light') {
            return $base;
        }

        $normalizedScorecard = $this->normalizeScorecard($scorecardRaw, $extraRaw, $wicketsRaw);
        $scorecardInnings = array_values($normalizedScorecard);
        $commentary = $this->normalizeCommentary($commentsRaw, $wicketsRaw);
        [$batters, $bowler] = $this->extractActiveCrease($scorecardRaw, $commentary);
        $recentBalls = array_slice($commentary, 0, 24);
        $playingXi = $this->normalizeLineups($lineupsRaw);

        $target = null;
        $currentRuns = null;
        $currentOvers = '';
        if (!empty($scorecardInnings)) {
            $lastInnings = end($scorecardInnings);
            $currentRuns = $lastInnings['runs'] ?? null;
            $currentOvers = (string) ($lastInnings['overs'] ?? '');
            if (count($scorecardInnings) >= 2 && isset($scorecardInnings[0]['runs'])) {
                $target = (int) $scorecardInnings[0]['runs'] + 1;
            }
        }

        return array_merge($base, [
            'scorecard' => $normalizedScorecard,
            'scorecard_innings' => $scorecardInnings,
            'target' => $target,
            'current_runs' => $currentRuns,
            'current_overs' => $currentOvers,
            'batters' => $batters,
            'bowler' => $bowler,
            'commentary' => $commentary,
            'recent_balls' => $recentBalls,
            'playing_xi' => $playingXi,
        ]);
    }

    /**
     * Execute HTTP GET to api-cricket.com with daily Redis quota tracking.
     */
    private function request(string $method, array $params = []): ?array
    {
        if ($this->apiKey === '') {
            Log::warning('ApiCricketService: Missing cricketapi_key.');
            return null;
        }

        $today = now('Asia/Kolkata')->format('Y-m-d');
        $quotaKey = "apicricket:calls:{$today}";

        try {
            $currentCalls = (int) Redis::get($quotaKey);
            if ($currentCalls >= self::DAILY_HARD_CAP) {
                Log::error("ApiCricketService: Hard daily quota reached ({$currentCalls}/" . self::DAILY_HARD_CAP . ").");
                return null;
            }
            if ($currentCalls >= self::DAILY_SOFT_CAP) {
                Log::warning("ApiCricketService: Soft daily quota reached ({$currentCalls}/" . self::DAILY_SOFT_CAP . ").");
            }
        } catch (\Throwable $e) {
            // Continue if Redis quota check fails
        }

        $query = array_merge([
            'method' => $method,
            'APIkey' => $this->apiKey,
        ], $params);

        try {
            $response = Http::timeout(8)
                ->withHeaders(['Connection' => 'keep-alive'])
                ->get($this->baseUrl . '/', $query);

            try {
                $count = Redis::incr($quotaKey);
                if ($count === 1) {
                    Redis::expire($quotaKey, 172800);
                }
                Redis::setex('apicricket:last_call_at', 172800, now('Asia/Kolkata')->format('h:i:s A') . ' IST');
                Redis::setex('apicricket:last_endpoint', 172800, $method);
            } catch (\Throwable $e) {
                try {
                    if (!Cache::has($quotaKey)) {
                        Cache::put($quotaKey, 0, 172800);
                    }
                    Cache::increment($quotaKey);
                    Cache::put('apicricket:last_call_at', now('Asia/Kolkata')->format('h:i:s A') . ' IST', 172800);
                    Cache::put('apicricket:last_endpoint', $method, 172800);
                } catch (\Throwable $e2) {
                    // Ignore cache increment errors
                }
            }

            if (!$response->successful()) {
                Log::warning("ApiCricketService HTTP {$response->status()} on {$method}");
                return null;
            }

            $json = $response->json();
            if (!is_array($json) || (int) ($json['success'] ?? 0) !== 1) {
                return null;
            }

            return $json;
        } catch (\Throwable $e) {
            Log::error("ApiCricketService request failed ({$method}): " . $e->getMessage());
            return null;
        }
    }

    private function normalizeFormat(string $eventType): string
    {
        $upper = strtoupper(trim($eventType));
        if (str_contains($upper, 'TEST') || str_contains($upper, 'FIRST-CLASS') || str_contains($upper, 'FIRST CLASS') || $upper === 'FC') {
            return 'TEST';
        }
        if (str_contains($upper, 'ODI') || str_contains($upper, 'ONE DAY') || str_contains($upper, 'LIST A')) {
            return 'ODI';
        }
        if (str_contains($upper, 'T20') || str_contains($upper, 'TWENTY20')) {
            return 'T20';
        }
        if (str_contains($upper, 'T10')) {
            return 'T10';
        }

        return $upper !== '' ? $upper : 'T20';
    }

    private function parseIstTime(string $dateStart, string $time): string
    {
        $dateStart = trim($dateStart);
        $time = trim($time);
        if ($dateStart === '') {
            return '';
        }

        try {
            $dtString = $time !== '' ? "{$dateStart} {$time}" : "{$dateStart} 00:00";
            return Carbon::parse($dtString, 'UTC')->setTimezone('Asia/Kolkata')->toIso8601String();
        } catch (\Throwable $e) {
            return $dateStart;
        }
    }

    private function determineMatchStatus(array $raw): string
    {
        return MatchStateNormalizer::classifyApiCricketStatus($raw);
    }

    private function deriveScoreFromExtra(string $teamName, array $extraRaw): string
    {
        $teamLower = strtolower(trim($teamName));
        if ($teamLower === '') {
            return '';
        }
        $matchedTotals = [];

        foreach ($extraRaw as $inningsTitle => $rows) {
            $strippedTitle = strtolower(trim((string) preg_replace('/\s+\d+\s*INN$/i', '', (string) $inningsTitle)));
            if ($strippedTitle === '' || ($strippedTitle !== $teamLower && !str_contains($strippedTitle, $teamLower) && !str_contains($teamLower, $strippedTitle))) {
                continue;
            }
            $firstRow = is_array($rows[0] ?? null) ? $rows[0] : (is_array($rows) ? $rows : []);
            $total = trim((string) ($firstRow['total'] ?? ''));
            $totalOvers = trim((string) ($firstRow['total_overs'] ?? ''));
            if ($total !== '') {
                if (!str_contains($total, '(') && $totalOvers !== '' && (float) $totalOvers > 0) {
                    $total .= " ({$totalOvers})";
                }
                $matchedTotals[] = $total;
            }
        }

        return implode(' & ', $matchedTotals);
    }

    private function normalizeScorecard(array $scorecardRaw, array $extraRaw, array $wicketsRaw): array
    {
        $inningsList = [];
        $inningsNo = 0;

        foreach ($scorecardRaw as $inningsTitle => $rows) {
            if (!is_array($rows)) {
                continue;
            }
            $inningsNo++;

            $batsmen = [];
            $bowlers = [];

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $type = $row['type'] ?? '';
                if ($type === 'Batsman') {
                    $batsmen[] = [
                        'player' => trim((string) ($row['player'] ?? '')),
                        'status' => trim((string) ($row['status'] ?? '')),
                        'runs' => (int) ($row['R'] ?? 0),
                        'balls' => (int) ($row['B'] ?? 0),
                        'fours' => (int) ($row['4s'] ?? 0),
                        'sixes' => (int) ($row['6s'] ?? 0),
                        'strike_rate' => (string) ($row['SR'] ?? '0.00'),
                    ];
                } elseif ($type === 'Bowler') {
                    $bowlers[] = [
                        'player' => trim((string) ($row['player'] ?? '')),
                        'overs' => (string) ($row['O'] ?? '0'),
                        'maidens' => (int) ($row['M'] ?? 0),
                        'runs' => (int) ($row['R'] ?? 0),
                        'wickets' => (int) ($row['W'] ?? 0),
                        'economy' => (string) ($row['ER'] ?? '0.00'),
                    ];
                }
            }

            $extraRow = [];
            if (isset($extraRaw[$inningsTitle]) && is_array($extraRaw[$inningsTitle])) {
                $firstExtra = is_array($extraRaw[$inningsTitle][0] ?? null)
                    ? $extraRaw[$inningsTitle][0]
                    : $extraRaw[$inningsTitle];
                $extraRow = [
                    'text' => trim((string) ($firstExtra['text'] ?? '')),
                    'total' => trim((string) ($firstExtra['total'] ?? '')),
                    'total_overs' => trim((string) ($firstExtra['total_overs'] ?? '')),
                ];
            }

            // CRITICAL: Upstream key quirk: balwer = dismissed batter's name, batsman = dismissal text + runs
            $wicketsList = [];
            if (isset($wicketsRaw[$inningsTitle]) && is_array($wicketsRaw[$inningsTitle])) {
                foreach ($wicketsRaw[$inningsTitle] as $w) {
                    if (!is_array($w)) {
                        continue;
                    }
                    $wicketsList[] = [
                        'fall' => trim((string) ($w['fall'] ?? '')),
                        'over' => trim((string) ($w['over'] ?? $w['overs'] ?? '')),
                        'overs' => trim((string) ($w['overs'] ?? $w['over'] ?? '')),
                        'balwer' => trim((string) ($w['balwer'] ?? '')),
                        'player' => trim((string) ($w['balwer'] ?? '')),
                        'dismissal' => trim((string) ($w['batsman'] ?? '')),
                        'score' => trim((string) ($w['score'] ?? '')),
                    ];
                }
            }

            $totalStr = $extraRow['total'] ?? '';
            $totalOversStr = $extraRow['total_overs'] ?? '';
            $runs = 0;
            $wickets = 0;
            if ($totalStr !== '' && preg_match('/^(\d+)(?:\/(\d+))?/', $totalStr, $tm)) {
                $runs = (int) $tm[1];
                $wickets = isset($tm[2]) ? (int) $tm[2] : 0;
            }
            $scoreWithOvers = $totalStr;
            if ($scoreWithOvers !== '' && !str_contains($scoreWithOvers, '(') && $totalOversStr !== '' && (float) $totalOversStr > 0) {
                $scoreWithOvers .= " ({$totalOversStr})";
            }

            $inningsList[$inningsTitle] = [
                'innings' => $inningsTitle,
                'innings_no' => $inningsNo,
                'innings_title' => $inningsTitle,
                'batting_team' => trim((string) preg_replace('/\s+\d+\s*INN$/i', '', (string) $inningsTitle)),
                'runs' => $runs,
                'wickets' => $wickets,
                'score' => $scoreWithOvers,
                'score_str' => $scoreWithOvers,
                'batting' => $batsmen,
                'batsmen' => $batsmen,
                'batters' => $batsmen,
                'bowlers' => $bowlers,
                'extra' => $extraRow,
                'extras' => $extraRow,
                'extras_text' => $extraRow['text'] ?? '',
                'total_overs' => $totalOversStr,
                'total_score' => $scoreWithOvers,
                'overs' => $totalOversStr,
                'fall_of_wickets' => $wicketsList,
            ];
        }

        return $inningsList;
    }

    private function extractActiveCrease(array $scorecardRaw, array $commentsRaw): array
    {
        if (empty($scorecardRaw)) {
            return [[], []];
        }

        $latestInningsRows = end($scorecardRaw);
        if (!is_array($latestInningsRows)) {
            return [[], []];
        }

        $batters = [];
        $bowlerRows = [];

        foreach ($latestInningsRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (($row['type'] ?? '') === 'Batsman') {
                $status = strtolower(trim((string) ($row['status'] ?? '')));
                if ($status === '' || $status === 'not out') {
                    $batters[] = [
                        'name' => trim((string) ($row['player'] ?? '')),
                        'runs' => (int) ($row['R'] ?? 0),
                        'balls' => (int) ($row['B'] ?? 0),
                        'fours' => (int) ($row['4s'] ?? 0),
                        'sixes' => (int) ($row['6s'] ?? 0),
                        'strike_rate' => (string) ($row['SR'] ?? '0.00'),
                    ];
                    if (count($batters) >= 2) {
                        break;
                    }
                }
            }
        }

        foreach ($latestInningsRows as $row) {
            if (is_array($row) && ($row['type'] ?? '') === 'Bowler') {
                $bowlerRows[] = $row;
            }
        }

        $activeBowler = [];
        if (!empty($bowlerRows)) {
            $commentBowler = '';
            $latestPost = trim((string) ($commentsRaw[0]['post'] ?? ''));
            if ($latestPost !== '' && preg_match('/^([^,]+?)\s+to\s+/i', $latestPost, $m)) {
                $commentBowler = strtolower(trim($m[1]));
            }

            $matchedRow = null;
            if ($commentBowler !== '') {
                foreach ($bowlerRows as $bRow) {
                    $bName = strtolower(trim((string) ($bRow['player'] ?? '')));
                    if ($bName !== '' && (str_contains($bName, $commentBowler) || str_contains($commentBowler, $bName))) {
                        $matchedRow = $bRow;
                        break;
                    }
                }
            }

            if ($matchedRow === null) {
                $highestOvers = -1.0;
                foreach ($bowlerRows as $bRow) {
                    $ov = (float) ($bRow['O'] ?? 0);
                    if ($ov > $highestOvers) {
                        $highestOvers = $ov;
                        $matchedRow = $bRow;
                    }
                }
                if ($matchedRow === null) {
                    $matchedRow = end($bowlerRows);
                }
            }

            $activeBowler = [
                'name' => trim((string) ($matchedRow['player'] ?? '')),
                'overs' => (string) ($matchedRow['O'] ?? '0'),
                'maidens' => (int) ($matchedRow['M'] ?? 0),
                'runs' => (int) ($matchedRow['R'] ?? 0),
                'wickets' => (int) ($matchedRow['W'] ?? 0),
                'economy' => (string) ($matchedRow['ER'] ?? '0.00'),
            ];
        }

        return [$batters, $activeBowler];
    }

    private function normalizeCommentary(array $commentsRaw, array $wicketsRaw = []): array
    {
        [$wicketMap, $latestWicketMap] = $this->buildWicketMap($wicketsRaw);
        $inningsMap = [];
        $nextInningsNo = 1;
        $grouped = [];

        foreach ($commentsRaw as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            // If keyed by innings (e.g. 'Live', 'Team 1 INN'), flatten it; otherwise list of balls
            $items = (isset($value['overs']) || isset($value['post'])) ? [$value] : $value;
            $keyLabel = is_string($key) ? trim($key) : '';

            foreach ($items as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $label = $keyLabel !== '' ? $keyLabel : trim((string) ($c['innings'] ?? ''));
                if ($label === '') {
                    $label = '1';
                }

                if (!isset($inningsMap[$label])) {
                    $inningsMap[$label] = $nextInningsNo++;
                }
                $inningsNo = $inningsMap[$label];

                $post = html_entity_decode(strip_tags((string) ($c['post'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $runs = trim((string) ($c['runs'] ?? '0'));
                $over = trim((string) ($c['overs'] ?? ''));
                $commentInnings = trim((string) ($c['innings'] ?? ''));
                $wicket = $wicketMap["{$label}|{$over}"]
                    ?? ($commentInnings !== '' ? ($wicketMap["{$commentInnings}|{$over}"] ?? null) : null)
                    ?? (strcasecmp($label, 'Live') === 0 ? ($latestWicketMap[$over] ?? null) : null);
                $isWicket = ($wicket !== null);
                if ($isWicket && ($runs === '' || $runs === '0')) {
                    $runs = 'W';
                }
                $ballVal = (string) ($c['ball'] ?? $c['balls'] ?? '');

                $grouped[$inningsNo][] = [
                    'innings' => (string) $inningsNo,
                    'innings_no' => $inningsNo,
                    'innings_label' => $label,
                    'overs' => $over,
                    'ball' => $ballVal,
                    'balls' => (string) ($c['balls'] ?? $ballVal),
                    'runs' => $runs,
                    'is_wicket' => $isWicket,
                    'wicket_info' => $wicket,
                    'is_four' => $runs === '4',
                    'is_six' => $runs === '6',
                    'post' => trim($post),
                ];
            }
        }

        if (empty($grouped)) {
            return [];
        }

        // Sort innings newest-first (e.g. 2 before 1), and within each innings sort overs DESC (newest-first)
        krsort($grouped, SORT_NUMERIC);
        $list = [];
        foreach ($grouped as $balls) {
            usort($balls, fn ($a, $b) => (float) ($b['overs'] ?? 0) <=> (float) ($a['overs'] ?? 0));
            foreach ($balls as $b) {
                $list[] = $b;
            }
        }

        return $list;
    }

    /**
     * Build a deterministic wicket lookup map keyed by "{innings}|{over}" from raw API wickets,
     * plus a fallback over-only map for the latest/active innings (used when commentary key is "Live").
     *
     * @return array{0: array<string, array{batter_name: string, dismissal: string, score: string, fall: string, wicket_no: int}>, 1: array<string, array{batter_name: string, dismissal: string, score: string, fall: string, wicket_no: int}>}
     */
    private function buildWicketMap(array $wicketsRaw): array
    {
        $map = [];
        $latestMap = [];

        foreach ($wicketsRaw as $inningsName => $entries) {
            if (!is_array($entries)) {
                continue;
            }
            $inningsKey = trim((string) $inningsName);
            $currentInningsMap = [];
            $index = 1;

            foreach ($entries as $w) {
                if (!is_array($w)) {
                    continue;
                }
                $fallRaw = trim((string) ($w['fall'] ?? ''));
                $overKey = trim(str_ireplace('ov', '', $fallRaw));
                if ($overKey === '') {
                    $index++;
                    continue;
                }

                // Upstream API key swap: 'balwer' holds dismissed batter name, 'batsman' holds dismissal text
                $dismissedBatter = trim((string) ($w['balwer'] ?? ''));
                $dismissalText = trim((string) ($w['batsman'] ?? ''));
                $teamScoreAtFall = trim((string) ($w['score'] ?? ''));

                $wicketNo = $index;
                if ($teamScoreAtFall !== '' && str_contains($teamScoreAtFall, '/')) {
                    $parts = explode('/', $teamScoreAtFall);
                    $parsedNo = (int) ($parts[1] ?? 0);
                    if ($parsedNo > 0) {
                        $wicketNo = $parsedNo;
                    }
                }

                $info = [
                    'batter_name' => $dismissedBatter,
                    'dismissal' => $dismissalText,
                    'score' => $teamScoreAtFall,
                    'fall' => $fallRaw,
                    'wicket_no' => $wicketNo,
                ];

                if ($inningsKey !== '') {
                    $map["{$inningsKey}|{$overKey}"] = $info;
                }
                $entryInnings = trim((string) ($w['innings'] ?? ''));
                if ($entryInnings !== '' && $entryInnings !== $inningsKey) {
                    $map["{$entryInnings}|{$overKey}"] = $info;
                }
                $currentInningsMap[$overKey] = $info;

                $index++;
            }

            if (!empty($currentInningsMap)) {
                $latestMap = $currentInningsMap;
            }
        }

        return [$map, $latestMap];
    }

    private function normalizeLineups(array $lineupsRaw): array
    {
        $mapSide = static function (array $side): array {
            $players = [];
            $starting = is_array($side['starting_lineups'] ?? null) ? $side['starting_lineups'] : [];
            foreach ($starting as $p) {
                if (is_array($p) && !empty($p['player'])) {
                    $players[] = ['name' => trim((string) $p['player'])];
                }
            }
            return $players;
        };

        return [
            'home' => $mapSide(is_array($lineupsRaw['home_team'] ?? null) ? $lineupsRaw['home_team'] : []),
            'away' => $mapSide(is_array($lineupsRaw['away_team'] ?? null) ? $lineupsRaw['away_team'] : []),
        ];
    }

    private function makeShortCode(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9\s]/', '', $name);
        $words = array_values(array_filter(explode(' ', trim((string) $clean))));
        if (count($words) >= 2) {
            $code = '';
            foreach (array_slice($words, 0, 3) as $word) {
                $code .= substr($word, 0, 1);
            }
            return strtoupper($code);
        }

        return strtoupper(substr((string) ($words[0] ?? 'TBC'), 0, 3));
    }

    private function getUncoveredMatchIds(): array
    {
        try {
            return ManagedMatch::where('is_covered', false)
                ->pluck('match_id')
                ->mapWithKeys(fn ($id) => [(string) $id => true])
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function getSkippedSeriesLookup(): array
    {
        try {
            return Cache::remember('cricket:v2:skipped_series', 60, fn () => SkippedSeries::getSkippedLookup());
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function invalidateCache(?string $matchId = null): void
    {
        try {
            $dateStart = now('Asia/Kolkata')->subDay()->format('Y-m-d');
            $dateStop = now('Asia/Kolkata')->addDays(7)->format('Y-m-d');
            Redis::del("cricket:v2:bulk:events:{$dateStart}:{$dateStop}");
            Redis::del('cricket:v2:live_matches');
            Redis::del('cricket:v2:odds:bulk');
            Redis::del('cricket:v2:skipped_series');
            if ($matchId !== null && $matchId !== '') {
                Redis::del("cricket:v2:match:{$matchId}");
                Redis::del("cricket:redis:match:{$matchId}");
                Redis::del("cricket:v2:odds:{$matchId}");
                Redis::del("cricket:v2:win_prob:{$matchId}");
                Redis::del("cricket:v2:events:single:{$matchId}");
            }
        } catch (\Throwable $e) {
            // Ignore Redis delete errors
        }
    }

    private function isSeriesSkipped(string $seriesName, array $skippedLookup): bool
    {
        if ($seriesName === '' || empty($skippedLookup)) {
            return false;
        }
        $slug = strtolower(trim($seriesName));
        return isset($skippedLookup[$slug]);
    }

    /**
     * Filter out matches belonging to skipped series (series_id or series_slug)
     * or explicitly uncovered matches (ManagedMatch.is_covered = false).
     */
    public function filterAllowedMatches(array $matches): array
    {
        if (empty($matches)) {
            return [];
        }

        $uncoveredIds = $this->getUncoveredMatchIds();
        $skippedLookup = $this->getSkippedSeriesLookup();

        return array_values(array_filter($matches, function (array $match) use ($uncoveredIds, $skippedLookup) {
            $rawStatus = trim((string) ($match['event_status'] ?? $match['status_note'] ?? ''));
            if (strcasecmp($rawStatus, 'Not covered Live') === 0) {
                return false;
            }

            $matchId = (string) ($match['match_id'] ?? '');
            if ($matchId !== '' && isset($uncoveredIds[$matchId])) {
                return false;
            }

            $seriesId = (string) ($match['series_id'] ?? '');
            if ($seriesId !== '' && isset($skippedLookup[$seriesId])) {
                return false;
            }

            $seriesName = (string) ($match['series_name'] ?? $match['series'] ?? '');
            if ($this->isSeriesSkipped($seriesName, $skippedLookup)) {
                return false;
            }

            return true;
        }));
    }

    /**
     * Calculate sleep seconds until the next non-skipped match start time (minus 30m buffer for Toss).
     * Clamped between 60s and 1800s (30 minutes).
     */
    public function getSecondsUntilNextActiveMatch(): int
    {
        $nowIst = now('Asia/Kolkata');

        try {
            $skippedLookup = $this->getSkippedSeriesLookup();

            $candidates = ManagedMatch::where('is_covered', true)
                ->whereNotNull('start_time_ist')
                ->where('start_time_ist', '>=', $nowIst->copy()->subMinutes(15))
                ->orderBy('start_time_ist', 'asc')
                ->limit(25)
                ->get();

            foreach ($candidates as $candidate) {
                $seriesId = (string) ($candidate->series_id ?? '');
                $seriesName = (string) ($candidate->series_name ?? '');
                if (($seriesId !== '' && isset($skippedLookup[$seriesId])) || $this->isSeriesSkipped($seriesName, $skippedLookup)) {
                    continue;
                }

                $startIst = Carbon::parse($candidate->start_time_ist, 'Asia/Kolkata');
                $wakeUp = $startIst->copy()->subMinutes(30);

                if ($wakeUp->isPast()) {
                    return 60;
                }

                return (int) min(1800, max(60, $nowIst->diffInSeconds($wakeUp)));
            }
        } catch (\Throwable $e) {
            Log::warning('ApiCricketService::getSecondsUntilNextActiveMatch failed: ' . $e->getMessage());
        }

        return 1800;
    }

    /**
     * Sync fresh api-cricket.com series & matches into SkippedSeries and ManagedMatch.
     */
    public function syncMatchCatalog(): array
    {
        $live = $this->getLiveScores(true);
        $dateStart = now('Asia/Kolkata')->subDay()->format('Y-m-d');
        $dateStop = now('Asia/Kolkata')->addDays(7)->format('Y-m-d');
        $events = $this->getEvents($dateStart, $dateStop);

        $merged = [];
        foreach (array_merge($live, $events['all'] ?? []) as $item) {
            $id = (string) ($item['match_id'] ?? '');
            if ($id !== '') {
                $merged[$id] = $item;
            }
        }

        $seriesGroups = [];
        $syncedMatches = 0;

        foreach ($merged as $match) {
            $seriesName = trim((string) ($match['series_name'] ?? ''));
            $seriesId = trim((string) ($match['series_id'] ?? ''));
            if ($seriesName !== '') {
                $slug = Str::slug($seriesName);
                if (!isset($seriesGroups[$slug])) {
                    $seriesGroups[$slug] = [
                        'series_name' => $seriesName,
                        'series_id' => $seriesId,
                        'live' => 0,
                        'upcoming' => 0,
                        'recent' => 0,
                    ];
                }
                if ($seriesId !== '' && $seriesGroups[$slug]['series_id'] === '') {
                    $seriesGroups[$slug]['series_id'] = $seriesId;
                }
                $status = $match['match_status'] ?? 'Upcoming';
                if (MatchStateNormalizer::isLiveStatus($status)) {
                    $seriesGroups[$slug]['live']++;
                } elseif ($status === 'Finished') {
                    $seriesGroups[$slug]['recent']++;
                } else {
                    $seriesGroups[$slug]['upcoming']++;
                }
            }

            try {
                $startTimeIst = !empty($match['start_time_ist'])
                    ? Carbon::parse($match['start_time_ist'])->setTimezone('Asia/Kolkata')
                    : null;

                ManagedMatch::updateOrCreate(
                    ['match_id' => (string) $match['match_id']],
                    [
                        'series_id' => $seriesId,
                        'series_name' => $seriesName,
                        'team_a' => $match['team_a'] ?? '',
                        'team_b' => $match['team_b'] ?? '',
                        'format' => $match['format'] ?? 'T20',
                        'match_type' => $match['format'] ?? 'T20',
                        'state' => $match['match_status'] ?? 'Upcoming',
                        'lifecycle_stage' => strtolower((string) ($match['match_status'] ?? 'upcoming')),
                        'start_time_ist' => $startTimeIst,
                    ]
                );
                $syncedMatches++;
            } catch (\Throwable $e) {
                Log::warning('syncMatchCatalog ManagedMatch error: ' . $e->getMessage());
            }
        }

        $syncedSeries = 0;
        foreach ($seriesGroups as $slug => $group) {
            try {
                $record = SkippedSeries::firstOrCreate(
                    ['series_slug' => $slug],
                    [
                        'series_name' => $group['series_name'],
                        'series_id' => $group['series_id'],
                        'is_skipped' => false,
                    ]
                );
                $record->update([
                    'series_name' => $group['series_name'],
                    'series_id' => $group['series_id'] ?: $record->series_id,
                    'live_matches_count' => $group['live'],
                    'upcoming_matches_count' => $group['upcoming'],
                    'recent_matches_count' => $group['recent'],
                ]);
                $syncedSeries++;
            } catch (\Throwable $e) {
                Log::warning('syncMatchCatalog SkippedSeries error: ' . $e->getMessage());
            }
        }

        return [
            'series_synced' => $syncedSeries,
            'matches_synced' => $syncedMatches,
        ];
    }

    /**
     * Return live quota telemetry for Filament Admin Dashboard.
     */
    public static function getQuotaTelemetry(): array
    {
        $todayKey = 'apicricket:calls:' . now('Asia/Kolkata')->format('Y-m-d');
        $usedToday = 0;
        $lastCallAt = null;
        $lastEndpoint = null;

        try {
            $redisVal = Redis::get($todayKey);
            if ($redisVal !== null) {
                $usedToday = (int) $redisVal;
            }
            $lastCallAt = Redis::get('apicricket:last_call_at');
            $lastEndpoint = Redis::get('apicricket:last_endpoint');
        } catch (\Throwable $e) {
            // Fallback to Cache store
        }

        if ($usedToday === 0) {
            $usedToday = (int) Cache::get($todayKey, 0);
        }
        $lastCallAt = $lastCallAt ?: Cache::get('apicricket:last_call_at');
        $lastEndpoint = $lastEndpoint ?: Cache::get('apicricket:last_endpoint');

        $dailyLimit = self::DAILY_HARD_CAP;
        $remainingToday = max(0, $dailyLimit - $usedToday);
        $usagePercent = $dailyLimit > 0 ? round(($usedToday / $dailyLimit) * 100, 1) : 0.0;

        return [
            'provider' => 'api-cricket.com',
            'plan_name' => 'Pro 8K Daily Plan',
            'daily_limit' => $dailyLimit,
            'used_today' => $usedToday,
            'remaining_today' => $remainingToday,
            'usage_percent' => $usagePercent,
            'last_call_at' => $lastCallAt,
            'last_endpoint' => $lastEndpoint,
        ];
    }

    private function redisGetJson(string $key): ?array
    {
        try {
            $raw = Redis::get($key);
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function redisSetJson(string $key, array $data, int $ttl): void
    {
        try {
            Redis::setex($key, $ttl, json_encode($data, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            // Ignore Redis write errors
        }
    }
}
