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
     * Get all live matches in 1 API call (cached 8s in Redis).
     * Also caches each normalized match individually in cricket:redis:match:{event_key} (TTL 30s).
     */
    public function getLiveScores(bool $forceRefresh = false): array
    {
        $cacheKey = 'cricket:redis:live_matches';

        if (!$forceRefresh) {
            $cached = $this->redisGetJson($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        $response = $this->request('get_livescore');
        if ($response === null) {
            return $this->redisGetJson($cacheKey) ?? [];
        }

        $rawList = is_array($response['result'] ?? null) ? $response['result'] : [];
        $normalized = [];

        foreach ($rawList as $raw) {
            if (!is_array($raw) || empty($raw['event_key'])) {
                continue;
            }
            $item = $this->normalizeEvent($raw);

            // Store individually for 0-extra-call match detail reads
            $this->redisSetJson('cricket:redis:match:' . $item['match_id'], $item, 30);

            if (($item['match_status'] ?? '') !== 'Live') {
                continue;
            }

            $normalized[] = $item;
        }

        $this->redisSetJson($cacheKey, $normalized, 4);

        return $normalized;
    }

    /**
     * Get events for a date range (cached 300s in Redis) and partition into live, upcoming, and recent.
     * Respects Admin ManagedMatch (is_covered) and SkippedSeries filters.
     */
    public function getEvents(string $dateStart, string $dateStop, ?string $eventKey = null): array
    {
        $cacheKey = $eventKey
            ? "cricket:redis:events:single:{$eventKey}"
            : "cricket:redis:events:{$dateStart}:{$dateStop}";

        $cached = $this->redisGetJson($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $params = [
            'date_start' => $dateStart,
            'date_stop' => $dateStop,
        ];
        if ($eventKey !== null) {
            $params['event_key'] = $eventKey;
        }

        $response = $this->request('get_events', $params);
        if ($response === null) {
            $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        return ['live' => [], 'upcoming' => [], 'recent' => [], 'all' => []];
        }

        $rawList = is_array($response['result'] ?? null) ? $response['result'] : [];
        $uncoveredIds = $this->getUncoveredMatchIds();
        $skippedLookup = $this->getSkippedSeriesLookup();

        $live = [];
        $upcoming = [];
        $recent = [];
        $all = [];

        foreach ($rawList as $raw) {
            if (!is_array($raw) || empty($raw['event_key'])) {
                continue;
            }

            $item = $this->normalizeEvent($raw);
            $matchId = $item['match_id'];

            if (isset($uncoveredIds[$matchId])) {
                continue;
            }
            if ($this->isSeriesSkipped($item['series_name'], $skippedLookup)) {
                continue;
            }

            $all[] = $item;

            if ($item['match_status'] === 'Live') {
                $live[] = $item;
            } elseif ($item['match_status'] === 'Finished') {
                $recent[] = $item;
            } else {
                $upcoming[] = $item;
            }
        }

        $partitioned = [
            'live' => $live,
            'upcoming' => $upcoming,
            'recent' => $recent,
            'all' => $all,
        ];

        $this->redisSetJson($cacheKey, $partitioned, 300);

        return $partitioned;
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
        $matchCacheKey = "cricket:redis:match:{$keyStr}";

        // Step A: Redis Fast Path
        $cached = $this->redisGetJson($matchCacheKey);
        if ($cached !== null && !empty($cached['match_id'])) {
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
                    return $stored;
                }
            }
        } catch (\Throwable $e) {
            Log::warning("ApiCricketService::getMatchDetail DB lookup failed for {$keyStr}: " . $e->getMessage());
        }

        // Step C: On-Demand Fallback with atomic lock
        $normalized = [];
        try {
            $lock = Cache::lock("lock:apicricket:event:{$keyStr}", 8);
            $lock->block(5, function () use ($keyStr, $matchCacheKey, &$normalized) {
                $recheck = $this->redisGetJson($matchCacheKey);
                if ($recheck !== null && !empty($recheck['match_id'])) {
                    $normalized = $recheck;
                    return;
                }

                $response = $this->request('get_events', ['event_key' => $keyStr]);
                $rawList = is_array($response['result'] ?? null) ? $response['result'] : [];
                if (!empty($rawList) && is_array($rawList[0] ?? null)) {
                    $normalized = $this->normalizeEvent($rawList[0]);
                    $ttl = ($normalized['match_status'] ?? '') === 'Live' ? 15 : 3600;
                    $this->redisSetJson($matchCacheKey, $normalized, $ttl);

                    if (($normalized['match_status'] ?? '') === 'Finished') {
                        try {
                            FinishedMatch::updateOrCreate(
                                ['match_id' => $keyStr],
                                [
                                    'series_name' => $normalized['series_name'] ?? '',
                                    'team_a' => $normalized['team_a'] ?? '',
                                    'team_b' => $normalized['team_b'] ?? '',
                                    'result' => $normalized['result'] ?? '',
                                    'match_data' => $normalized,
                                    'match_json' => $normalized,
                                ]
                            );
                        } catch (\Throwable $e) {
                            // Ignore archive write error
                        }
                    }
                }
            });
        } catch (\Throwable $e) {
            // Fallback without lock if cache lock unavailable
            $normalized = $this->getSingleEvent($keyStr);
        }

        return !empty($normalized) ? $this->hydrateCachedOdds($normalized, $keyStr) : [];
    }

    private function hydrateCachedOdds(array $match, string $keyStr): array
    {
        $odds = $this->redisGetJson("cricket:redis:odds:{$keyStr}");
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
        return $match;
    }

    /**
     * Get a single event: checks cricket:redis:match:{eventKey} first,
     * otherwise calls method=get_events&event_key={eventKey} once.
     */
    public function getSingleEvent(string|int $eventKey): array
    {
        $keyStr = (string) $eventKey;
        $matchCacheKey = "cricket:redis:match:{$keyStr}";

        $cached = $this->redisGetJson($matchCacheKey);
        if ($cached !== null && !empty($cached['match_id'])) {
            return $cached;
        }

        $response = $this->request('get_events', ['event_key' => $keyStr]);
        $rawList = is_array($response['result'] ?? null) ? $response['result'] : [];

        if (empty($rawList) || !is_array($rawList[0] ?? null)) {
            $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        return [];
        }

        $normalized = $this->normalizeEvent($rawList[0]);
        $ttl = $normalized['match_status'] === 'Live' ? 30 : 300;
        $this->redisSetJson($matchCacheKey, $normalized, $ttl);

        return $normalized;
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
            $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        return [];
        }

        $eventOdds = $result[$keyStr];
        $market = $eventOdds['Home/Away'] ?? ($eventOdds['3Way Result'] ?? null);

        if (!is_array($market) || empty($market)) {
            $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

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
            $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        return [];
        }

        $favSide = $homeDecimal <= $awayDecimal ? 'Home' : 'Away';
        $favOdds = min($homeDecimal, $awayDecimal);

        $minRate = null;
        $maxRate = null;
        if ($favOdds > 1.0 && $favOdds < 2.0) {
            $minRate = (int) round(($favOdds - 1.0) * 100);
            $maxRate = $minRate + 2;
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
    public function normalizeEvent(array $raw): array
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

        $scoreA = trim((string) ($raw['event_home_final_result'] ?? ''));
        $scoreA2 = trim((string) ($raw['event_home_final_result_2'] ?? ''));
        if ($scoreA2 !== '' && !str_contains($scoreA, $scoreA2)) {
            $scoreA = $scoreA !== '' ? "{$scoreA} & {$scoreA2}" : $scoreA2;
        }

        $scoreB = trim((string) ($raw['event_away_final_result'] ?? ''));
        $scoreB2 = trim((string) ($raw['event_away_final_result_2'] ?? ''));
        if ($scoreB2 !== '' && !str_contains($scoreB, $scoreB2)) {
            $scoreB = $scoreB !== '' ? "{$scoreB} & {$scoreB2}" : $scoreB2;
        }

        if ($scoreA === '' && $teamA !== '' && ($matchStatus === 'Live' || $matchStatus === 'Finished')) {
            $scoreA = $this->deriveScoreFromExtra($teamA, $extraRaw);
        }
        if ($scoreB === '' && $teamB !== '' && ($matchStatus === 'Live' || $matchStatus === 'Finished')) {
            $scoreB = $this->deriveScoreFromExtra($teamB, $extraRaw);
        }

        $statusNote = trim((string) (($raw['event_status_info'] ?? '') ?: ($raw['event_status'] ?? '')));

        $normalizedScorecard = $this->normalizeScorecard($scorecardRaw, $extraRaw, $wicketsRaw);
        [$batters, $bowler] = $this->extractActiveCrease($scorecardRaw, $commentsRaw);
        $commentary = $this->normalizeCommentary($commentsRaw);
        $recentBalls = array_slice($commentary, 0, 12);
        $playingXi = $this->normalizeLineups($lineupsRaw);

        $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        return [
            'match_id' => $matchId,
            'series' => $seriesName,
            'series_name' => $seriesName,
            'series_id' => $seriesId,
            'matchs' => $matchDesc,
            'match_desc' => $matchDesc,
            'format' => $format,
            'match_type' => $format,
            'match_date' => $matchDate,
            'match_time' => $matchTime,
            'start_time_ist' => $startTimeIst,
            'team_a' => $teamA,
            'team_a_short' => $this->makeShortCode($teamA),
            'team_a_img' => (string) ($raw['event_home_team_logo'] ?? ''),
            'team_b' => $teamB,
            'team_b_short' => $this->makeShortCode($teamB),
            'team_b_img' => (string) ($raw['event_away_team_logo'] ?? ''),
            'score_a' => $scoreA,
            'team_a_scores' => $scoreA,
            'team_a_score' => $scoreA,
            'team_a_over' => '',
            'team_a_rr' => (string) ($raw['event_home_rr'] ?? ''),
            'score_b' => $scoreB,
            'team_b_scores' => $scoreB,
            'team_b_score' => $scoreB,
            'team_b_over' => '',
            'team_b_rr' => (string) ($raw['event_away_rr'] ?? ''),
            'score' => trim($scoreA . ($scoreA !== '' && $scoreB !== '' ? ' | ' : '') . $scoreB),
            'home_rr' => (string) ($raw['event_home_rr'] ?? ''),
            'away_rr' => (string) ($raw['event_away_rr'] ?? ''),
            'match_status' => $matchStatus,
            'is_live' => $matchStatus === 'Live',
            'result' => $matchResult,
            'status_note' => $statusNote,
            'toss' => trim((string) ($raw['event_toss'] ?? '')),
            'venue' => trim((string) ($raw['event_stadium'] ?? '')) ?: 'Not provided',
            'man_of_match' => trim((string) ($raw['event_man_of_match'] ?? '')),
            'batters' => $batters,
            'batsman' => $batters,
            'bowler' => $bowler,
            'scorecard' => $normalizedScorecard,
            'playing_xi' => $playingXi,
            'team_a_squad' => $playingXi['home'] ?? [],
            'team_b_squad' => $playingXi['away'] ?? [],
            'recent_balls' => $recentBalls,
            'commentary' => $commentary,
        ];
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
            $response = Http::timeout(12)
                ->retry(2, 200)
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
        $status = (string) ($raw['event_status'] ?? '');
        if (preg_match('/Stumps/i', $status)) {
            return (string) ($raw['event_live'] ?? '0') === '1' ? 'Live' : 'Upcoming';
        }

        if (preg_match('/Finished|Won|Drawn|Abandoned|No Result|Complete|Cancell?ed/i', $status)) {
            return 'Finished';
        }

        if ((string) ($raw['event_live'] ?? '0') === '1') {
            return 'Live';
        }

        return 'Upcoming';
    }

    private function deriveScoreFromExtra(string $teamName, array $extraRaw): string
    {
        $teamLower = strtolower($teamName);
        $matchedTotals = [];

        foreach ($extraRaw as $inningsTitle => $rows) {
            if (!str_contains(strtolower((string) $inningsTitle), $teamLower)) {
                continue;
            }
            $firstRow = is_array($rows[0] ?? null) ? $rows[0] : (is_array($rows) ? $rows : []);
            $total = trim((string) ($firstRow['total'] ?? ''));
            if ($total !== '') {
                $matchedTotals[] = $total;
            }
        }

        return implode(' & ', $matchedTotals);
    }

    private function normalizeScorecard(array $scorecardRaw, array $extraRaw, array $wicketsRaw): array
    {
        $inningsList = [];

        foreach ($scorecardRaw as $inningsTitle => $rows) {
            if (!is_array($rows)) {
                continue;
            }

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
                        'player' => trim((string) ($w['balwer'] ?? '')),
                        'dismissal' => trim((string) ($w['batsman'] ?? '')),
                        'score' => trim((string) ($w['score'] ?? '')),
                    ];
                }
            }

            $inningsList[$inningsTitle] = [
                'innings' => $inningsTitle,
                'innings_title' => $inningsTitle,
                'batsmen' => $batsmen,
                'batters' => $batsmen,
                'bowlers' => $bowlers,
                'extra' => $extraRow,
                'extras' => $extraRow,
                'wickets' => $wicketsList,
                'fall_of_wickets' => $wicketsList,
            ];
        }

        return $inningsList;
    }

    private function extractActiveCrease(array $scorecardRaw, array $commentsRaw): array
    {
        if (empty($scorecardRaw)) {
            $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        return [[], []];
        }

        $latestInningsRows = end($scorecardRaw);
        if (!is_array($latestInningsRows)) {
            $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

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
                $matchedRow = end($bowlerRows);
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

        $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        return [$batters, $activeBowler];
    }

    private function normalizeCommentary(array $commentsRaw): array
    {
        $list = [];
        foreach ($commentsRaw as $c) {
            if (!is_array($c)) {
                continue;
            }
            $post = html_entity_decode(strip_tags((string) ($c['post'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $runs = trim((string) ($c['runs'] ?? '0'));
            $isWicket = $this->isWicketEvent($runs, $post);

            $list[] = [
                'innings' => (string) ($c['innings'] ?? ''),
                'overs' => (string) ($c['overs'] ?? ''),
                'balls' => (string) ($c['balls'] ?? ''),
                'runs' => $runs,
                'is_wicket' => $isWicket,
                'is_four' => $runs === '4',
                'is_six' => $runs === '6',
                'post' => trim($post),
            ];
        }

        return $list;
    }

    /**
     * Strict wicket classification: never use loose str_contains('w') or lowercase 'out'.
     */
    private function isWicketEvent(string $runs, string $post): bool
    {
        if (strtoupper($runs) === 'W') {
            return true;
        }

        return (bool) preg_match('/\b(b\s|c\s|lbw|run out|st\s|hit wicket)\b/i', $post);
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

        $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        return [
            'home' => $mapSide(is_array($lineupsRaw['home_team'] ?? null) ? $lineupsRaw['home_team'] : []),
            'away' => $mapSide(is_array($lineupsRaw['away_team'] ?? null) ? $lineupsRaw['away_team'] : []),
        ];
    }

    private function makeShortCode(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9\s]/', '', $name);
        $words = array_values(array_filter(explode(' ', trim((string) $clean))));
        if (count($words) >= 3) {
            return strtoupper(substr($words[0], 0, 1) . substr($words[1], 0, 1) . substr($words[2], 0, 1));
        }
        if (count($words) === 2) {
            return strtoupper(substr($words[0], 0, 2) . substr($words[1], 0, 1));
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
            $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        return [];
        }
    }

    private function getSkippedSeriesLookup(): array
    {
        try {
            return SkippedSeries::getSkippedLookup();
        } catch (\Throwable $e) {
            $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        return [];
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
            $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

        return [];
        }

        $uncoveredIds = $this->getUncoveredMatchIds();
        $skippedLookup = $this->getSkippedSeriesLookup();

        return array_values(array_filter($matches, function (array $match) use ($uncoveredIds, $skippedLookup) {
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
                if ($status === 'Live') {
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

        $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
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

        $eventStatus = trim((string) ($raw['event_status'] ?? ''));
        $matchResult = $eventStatus;
        if ($matchStatus === 'Finished' && $statusNote !== '') {
            $matchResult = ($eventStatus !== '' && stripos($statusNote, $eventStatus) === false)
                ? "{$eventStatus} - {$statusNote}"
                : $statusNote;
        }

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
