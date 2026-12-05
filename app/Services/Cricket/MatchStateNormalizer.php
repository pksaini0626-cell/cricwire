<?php

namespace App\Services\Cricket;

use Carbon\Carbon;

class MatchStateNormalizer
{
    /**
     * Keywords in state/status/match_status indicating a finished match.
     */
    private const FINISHED_STATE_KEYWORDS = [
        'complete',
        'completed',
        'finished',
        'result',
        'abandon',
        'abandoned',
        'cancel',
        'cancelled',
        'draw',
        'drawn',
        'tie',
        'tied',
        'no result',
        'ended',
    ];

    /**
     * Phrases in result/status text indicating a finished match.
     */
    private const FINISHED_RESULT_PHRASES = [
        'won by',
        'beat ',
        'defeated',
        'match drawn',
        'match tied',
        'no result',
        'abandoned',
        'series drawn',
        'awarded',
        'target chased',
    ];

    /**
     * Keywords in state/status indicating an active live match.
     */
    private const LIVE_STATE_KEYWORDS = [
        'live',
        'in progress',
        'innings break',
        'stumps',
        'lunch',
        'tea',
        'day ',
        'rain',
        'delay',
    ];

    /**
     * Single authoritative classifier: returns 'live', 'upcoming', or 'finished'.
     *
     * @param array<string, mixed> $match
     * @param array<int|string, bool|int|string> $archivedIds Map or list of archived match IDs from finished_matches
     */
    public static function classify(array $match, array $archivedIds = []): string
    {
        $matchId = (string) ($match['match_id'] ?? $match['id'] ?? '');

        // Rule A — DB Archive Override (Highest Priority)
        if ($matchId !== '' && (isset($archivedIds[$matchId]) || in_array($matchId, $archivedIds, true))) {
            return 'finished';
        }

        // Rule B — Finished / Completed Detection
        if (self::isFinished($match)) {
            return 'finished';
        }

        // Rule C — Live Detection
        if (self::isLive($match)) {
            return 'live';
        }

        // Rule D — Upcoming Default
        return 'upcoming';
    }

    /**
     * Rule B: Determine if a match is finished/completed.
     */
    public static function isFinished(array $match): bool
    {
        $state = strtolower(trim((string) ($match['state'] ?? '')));
        $status = strtolower(trim((string) ($match['status'] ?? '')));
        $matchStatus = strtolower(trim((string) ($match['match_status'] ?? '')));
        $matchDesc = strtolower(trim((string) ($match['match_desc'] ?? '')));
        $result = strtolower(trim((string) ($match['result'] ?? $match['result_text'] ?? '')));

        if (in_array($state, ['3', 'finished', 'complete', 'completed', 'final'], true)) {
            return true;
        }

        $stateFields = array_filter([$state, $status, $matchStatus], fn ($v) => $v !== '');
        foreach ($stateFields as $field) {
            foreach (self::FINISHED_STATE_KEYWORDS as $kw) {
                if (str_contains($field, $kw)) {
                    return true;
                }
            }
        }

        $resultFields = array_filter([$result, $status], fn ($v) => $v !== '');
        foreach ($resultFields as $field) {
            foreach (self::FINISHED_RESULT_PHRASES as $phrase) {
                if (str_contains($field, $phrase)) {
                    return true;
                }
            }
        }

        // Chasing innings target achieved or 2nd innings all out / overs exhausted
        $target = (int) ($match['target'] ?? $match['target_runs'] ?? 0);
        if ($target > 0) {
            $currentRuns = self::extractCurrentRuns($match);
            if ($currentRuns !== null && $currentRuns >= $target) {
                return true;
            }

            $liveInning = $match['live_inning'] ?? [];
            if (is_array($liveInning) && !empty($liveInning)) {
                $wickets = (int) ($liveInning['wickets'] ?? $liveInning['wkts'] ?? 0);
                if ($wickets >= 10) {
                    return true;
                }
            }
        }

        // Stale Live Timeout Guard
        if (self::isStaleLiveMatch($match, $state, $status, $result)) {
            return true;
        }

        return false;
    }

    /**
     * Rule C: Determine if a match is actively live.
     */
    public static function isLive(array $match): bool
    {
        if (self::isFinished($match)) {
            return false;
        }

        $state = strtolower(trim((string) ($match['state'] ?? '')));
        $status = strtolower(trim((string) ($match['status'] ?? $match['match_status'] ?? '')));

        foreach (self::LIVE_STATE_KEYWORDS as $kw) {
            if (($state !== '' && str_contains($state, $kw)) || ($status !== '' && str_contains($status, $kw))) {
                return true;
            }
        }

        $scores = self::extractRawScores($match);
        if (!self::isEmptyScore($scores['score_a']) || !self::isEmptyScore($scores['score_b'])) {
            return true;
        }

        $needRunBall = trim((string) ($match['need_run_ball'] ?? ''));
        $target = (int) ($match['target'] ?? $match['target_runs'] ?? 0);
        $toss = trim((string) ($match['toss'] ?? ''));
        $isExplicitScheduled = in_array($state, ['scheduled', 'upcoming', 'not started', 'preview', '0'], true)
            || in_array($status, ['scheduled', 'upcoming', 'not started', 'preview', '0'], true);

        if ($needRunBall !== '' || $target > 0) {
            return true;
        }

        if ($toss !== '' && !$isExplicitScheduled && !CricketLiveApiService::isUndecidedToss($toss)) {
            return true;
        }

        return false;
    }

    /**
     * Normalize both teams' scores from all possible keys & optional scorecard innings,
     * enforcing the strict Anti-"Yet to bat" Guarantee.
     *
     * @return array{score_a: string, score_b: string}
     */
    public static function normalizeScores(array $match, array $scorecard = [], ?string $bucket = null): array
    {
        $bucket = $bucket ?? self::classify($match);
        $raw = self::extractRawScores($match);
        $scoreA = $raw['score_a'];
        $scoreB = $raw['score_b'];

        // Hydrate from scorecard innings if either score is missing
        if ((self::isEmptyScore($scoreA) || self::isEmptyScore($scoreB)) && !empty($scorecard)) {
            $innings = $scorecard['innings'] ?? $scorecard['scorecard'] ?? $scorecard;
            if (is_array($innings)) {
                $teamAName = strtolower(trim((string) ($match['team_a'] ?? $match['team1'] ?? '')));
                $teamAShort = strtolower(trim((string) ($match['team_a_short'] ?? $match['team1_short'] ?? '')));
                $teamBName = strtolower(trim((string) ($match['team_b'] ?? $match['team2'] ?? '')));
                $teamBShort = strtolower(trim((string) ($match['team_b_short'] ?? $match['team2_short'] ?? '')));

                $teamAInnings = [];
                $teamBInnings = [];

                foreach (array_values($innings) as $idx => $inn) {
                    if (!is_array($inn)) {
                        continue;
                    }
                    $formatted = self::formatInningScore($inn);
                    if ($formatted === '') {
                        continue;
                    }

                    $innTeam = strtolower(trim((string) ($inn['batting_team'] ?? $inn['bat_team'] ?? $inn['team_name'] ?? $inn['team'] ?? '')));
                    $matchedA = self::teamMatchesInning($innTeam, $teamAName, $teamAShort);
                    $matchedB = self::teamMatchesInning($innTeam, $teamBName, $teamBShort);

                    if ($matchedA && !$matchedB) {
                        $teamAInnings[] = $formatted;
                    } elseif ($matchedB && !$matchedA) {
                        $teamBInnings[] = $formatted;
                    } elseif ($idx % 2 === 0) {
                        $teamAInnings[] = $formatted;
                    } else {
                        $teamBInnings[] = $formatted;
                    }
                }

                if (self::isEmptyScore($scoreA) && !empty($teamAInnings)) {
                    $scoreA = implode(' & ', $teamAInnings);
                }
                if (self::isEmptyScore($scoreB) && !empty($teamBInnings)) {
                    $scoreB = implode(' & ', $teamBInnings);
                }
            }
        }

        // Clean placeholder strings
        if (self::isEmptyScore($scoreA)) {
            $scoreA = '';
        }
        if (self::isEmptyScore($scoreB)) {
            $scoreB = '';
        }

        // Absolute "Yet to bat" & No-False-DNB Rendering Rule
        if ($bucket === 'finished') {
            // Never default empty finished scores to "DNB" or "Yet to bat"
            return ['score_a' => $scoreA, 'score_b' => $scoreB];
        }

        if ($bucket === 'live') {
            $hasPlayStarted = trim((string) ($match['need_run_ball'] ?? '')) !== ''
                || (int) ($match['target'] ?? $match['target_runs'] ?? 0) > 0
                || trim((string) ($match['toss'] ?? '')) !== '';

            // 1st innings: one team has a score, the other may show "Yet to bat"
            if ($scoreA !== '' && $scoreB === '') {
                $scoreB = 'Yet to bat';
            } elseif ($scoreB !== '' && $scoreA === '') {
                $scoreA = 'Yet to bat';
            } elseif ($scoreA === '' && $scoreB === '' && $hasPlayStarted) {
                // Never render "Yet to bat" on BOTH teams when play has begun
                $scoreA = 'In Progress';
                $scoreB = '-';
            }
        }

        return ['score_a' => $scoreA, 'score_b' => $scoreB];
    }

    /**
     * Extract raw score strings from all known payload keys.
     *
     * @return array{score_a: string, score_b: string}
     */
    public static function extractRawScores(array $match): array
    {
        $scoreA = self::firstNonEmptyString([
            $match['score_a'] ?? null,
            $match['team_a_scores'] ?? null,
            $match['team_a_score'] ?? null,
        ]);

        $scoreB = self::firstNonEmptyString([
            $match['score_b'] ?? null,
            $match['team_b_scores'] ?? null,
            $match['team_b_score'] ?? null,
        ]);

        if (($scoreA === '' || $scoreB === '') && !empty($match['live_inning']) && is_array($match['live_inning'])) {
            $liveInnFormatted = self::formatInningScore($match['live_inning']);
            if ($liveInnFormatted !== '') {
                if ($scoreA === '') {
                    $scoreA = $liveInnFormatted;
                } elseif ($scoreB === '') {
                    $scoreB = $liveInnFormatted;
                }
            }
        }

        return ['score_a' => $scoreA, 'score_b' => $scoreB];
    }

    /**
     * Format an inning array into "runs/wickets (overs ov)" or "runs/wickets (overs)".
     */
    public static function formatInningScore(array $inn): string
    {
        $str = $inn['score_str'] ?? $inn['score'] ?? null;
        if (is_string($str) && trim($str) !== '') {
            return trim($str);
        }

        $runs = $inn['runs'] ?? $inn['total_runs'] ?? $inn['score_runs'] ?? null;
        if ($runs === null || $runs === '') {
            return '';
        }

        $wickets = $inn['wickets'] ?? $inn['wkts'] ?? $inn['total_wickets'] ?? 0;
        $overs = $inn['overs'] ?? $inn['over'] ?? $inn['total_overs'] ?? '';

        $base = "{$runs}/{$wickets}";
        if ($overs !== '' && $overs !== null) {
            $base .= " ({$overs} ov)";
        }

        return $base;
    }

    /**
     * Match an inning's batting team string against team full name or short code.
     */
    private static function teamMatchesInning(string $innTeam, string $teamName, string $teamShort): bool
    {
        if ($innTeam === '') {
            return false;
        }
        if ($teamName !== '' && (str_contains($innTeam, $teamName) || str_contains($teamName, $innTeam))) {
            return true;
        }
        if ($teamShort !== '' && ($innTeam === $teamShort || str_contains($innTeam, $teamShort))) {
            return true;
        }
        return false;
    }

    /**
     * Check if a score string is effectively empty or a placeholder.
     */
    public static function isEmptyScore(?string $score): bool
    {
        if ($score === null) {
            return true;
        }
        $lower = strtolower(trim($score));
        return in_array($lower, ['', 'yet to bat', 'dnb', 'dnb - did not bat', 'did not bat', 'null', 'n/a', '-', '0/0', '0/0 (0)', '0/0 (0.0)'], true);
    }

    /**
     * Extract current runs from live_inning or score_b/score_a for target comparison.
     */
    private static function extractCurrentRuns(array $match): ?int
    {
        if (!empty($match['live_inning']) && is_array($match['live_inning'])) {
            $runs = $match['live_inning']['runs'] ?? null;
            if (is_numeric($runs)) {
                return (int) $runs;
            }
        }

        $raw = self::extractRawScores($match);
        foreach ([$raw['score_b'], $raw['score_a']] as $score) {
            if ($score !== '' && preg_match('/^(\d+)\s*\//', trim($score), $m)) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /**
     * Stale Live Timeout Guard:
     * If state says live/in progress, result is empty, and start_time_ist was > 6h ago (T20/T10/Hundred)
     * or > 12h ago (ODI), classify as finished.
     */
    private static function isStaleLiveMatch(array $match, string $state, string $status, string $result): bool
    {
        if ($result !== '') {
            return false;
        }

        $looksLive = str_contains($state, 'live') || str_contains($state, 'in progress')
            || str_contains($status, 'live') || str_contains($status, 'in progress');

        if (!$looksLive) {
            return false;
        }

        // Never timeout-finish a match that was freshly synced within the last 30 minutes
        $freshTs = $match['server_updated_at'] ?? $match['updated_at'] ?? null;
        if (is_string($freshTs) && $freshTs !== '') {
            try {
                if (Carbon::parse($freshTs)->diffInMinutes(now(), false) < 30) {
                    return false;
                }
            } catch (\Throwable) {
            }
        }

        $startRaw = $match['start_time_ist'] ?? $match['date_wise'] ?? null;
        if (empty($startRaw) || !is_string($startRaw)) {
            return false;
        }

        // Require an explicit date in the timestamp so bare times like "01:40 PM" don't false-trigger
        if (!preg_match('/\d{4}-\d{2}-\d{2}|[a-z]{3}\s+\d{1,2}/i', $startRaw)) {
            return false;
        }

        try {
            $startTime = Carbon::parse($startRaw, 'Asia/Kolkata');
        } catch (\Throwable) {
            return false;
        }

        $format = strtolower((string) ($match['match_type'] ?? $match['format'] ?? $match['matchs'] ?? ''));
        $maxHours = str_contains($format, 'odi') ? 12 : 6;

        // Do not apply 6h/12h timeout to multi-day Test matches
        if (str_contains($format, 'test')) {
            return false;
        }

        return $startTime->diffInHours(now('Asia/Kolkata'), false) > $maxHours;
    }

    private static function firstNonEmptyString(array $candidates): string
    {
        foreach ($candidates as $val) {
            if (is_string($val) && trim($val) !== '') {
                return trim($val);
            }
            if (is_numeric($val)) {
                return (string) $val;
            }
        }
        return '';
    }

    /**
     * Canonical status machine for api-cricket.com:
     * Finished, Live, Live-Stumps, Live-Interval, Live-Rain, Upcoming.
     * Stumps is ALWAYS Live section, never Upcoming.
     */
    public static function classifyApiCricketStatus(array $raw): string
    {
        $status = trim((string) ($raw['event_status'] ?? ''));
        $isLiveFlag = (string) ($raw['event_live'] ?? '0') === '1';

        if (preg_match('/Stumps/i', $status)) {
            return 'Live-Stumps';
        }

        if (preg_match('/Innings\s*Break|Lunch|Tea|Drinks|Interval|\bBreak\b/i', $status)) {
            return 'Live-Interval';
        }

        if (preg_match('/Rain|Delay|Wet\s*Outfield|Bad\s*Light|Inspection/i', $status)) {
            return 'Live-Rain';
        }

        if (preg_match('/Finished|Won|Drawn|Abandoned|No Result|Complete|Cancell?ed/i', $status)) {
            return 'Finished';
        }

        if ($isLiveFlag || preg_match('/\bLive\b|In\s*Progress|Day\s*\d/i', $status)) {
            return 'Live';
        }

        return 'Upcoming';
    }

    public static function isLiveStatus(string $status): bool
    {
        return in_array($status, ['Live', 'Live-Stumps', 'Live-Interval', 'Live-Rain'], true);
    }

    /**
     * Parse a single commentary delivery into display label, type, and runs_value.
     *
     * @return array{display: string, type: string, runs_value: int}
     */
    public static function parseBallOutcome(array $comment): array
    {
        $runsRaw = trim((string) ($comment['runs'] ?? $comment['run'] ?? ''));
        $post = trim((string) ($comment['post'] ?? $comment['text'] ?? $comment['commentary'] ?? $comment['comm'] ?? $comment['description'] ?? $comment['title'] ?? ''));
        $postLower = strtolower($post);

        // 1. Wicket
        if (preg_match('/\b(out|caught|bowled|lbw|run\s+out|stumped|hit\s+wicket)\b/i', $postLower)) {
            $runsValue = 0;
            if (preg_match('/(\d+)\s*runs?\b/i', $postLower, $m)) {
                $runsValue = (int) $m[1];
            } elseif ($runsRaw !== '' && is_numeric($runsRaw)) {
                $runsValue = (int) $runsRaw;
            }

            return [
                'display' => 'W',
                'type' => 'wicket',
                'runs_value' => $runsValue,
            ];
        }

        // 2. Wide
        if (str_contains($postLower, 'wide')) {
            $extra = 0;
            if (preg_match('/(\d+)\s*runs?\b/i', $postLower, $m)) {
                $extra = (int) $m[1];
            } elseif ($runsRaw !== '' && is_numeric($runsRaw) && (int) $runsRaw > 1) {
                $extra = (int) $runsRaw - 1;
            }

            return [
                'display' => $extra > 0 ? "Wd+{$extra}" : 'Wd',
                'type' => 'wide',
                'runs_value' => 1 + $extra,
            ];
        }

        // 3. No ball
        if (str_contains($postLower, 'no ball') || str_contains($postLower, 'no-ball')) {
            $extra = 0;
            if (str_contains($post, 'FOUR') || str_contains($post, 'Four') || str_contains($postLower, '4 runs')) {
                $extra = 4;
            } elseif (str_contains($post, 'SIX') || str_contains($post, 'Six') || str_contains($postLower, '6 runs')) {
                $extra = 6;
            } elseif (preg_match('/(\d+)\s*runs?\b/i', $postLower, $m)) {
                $extra = (int) $m[1];
            } elseif ($runsRaw !== '' && is_numeric($runsRaw) && (int) $runsRaw > 1) {
                $extra = (int) $runsRaw - 1;
            }

            return [
                'display' => $extra > 0 ? "Nb+{$extra}" : 'Nb',
                'type' => 'noball',
                'runs_value' => 1 + $extra,
            ];
        }

        // 4. Four
        if (str_contains($post, 'FOUR') || str_contains($post, 'Four') || str_contains($postLower, '4 runs') || $runsRaw === '4') {
            return [
                'display' => '4',
                'type' => 'four',
                'runs_value' => 4,
            ];
        }

        // 5. Six
        if (str_contains($post, 'SIX') || str_contains($post, 'Six') || str_contains($postLower, '6 runs') || $runsRaw === '6') {
            return [
                'display' => '6',
                'type' => 'six',
                'runs_value' => 6,
            ];
        }

        // 6. Leg bye / Bye
        if (str_contains($postLower, 'leg bye') || str_contains($postLower, 'bye')) {
            $isLegBye = str_contains($postLower, 'leg bye');
            $suffix = $isLegBye ? 'lb' : 'b';
            $runsValue = 0;
            if (preg_match('/(\d+)\s*(?:leg\s+byes?|byes?)\b/i', $postLower, $m)) {
                $runsValue = (int) $m[1];
            } elseif ($runsRaw !== '' && is_numeric($runsRaw)) {
                $runsValue = (int) $runsRaw;
            }

            return [
                'display' => $runsValue > 0 ? "{$runsValue}{$suffix}" : $suffix,
                'type' => $isLegBye ? 'legbye' : 'bye',
                'runs_value' => $runsValue,
            ];
        }

        // 7. Use runs field as integer
        if ($runsRaw !== '' && is_numeric($runsRaw)) {
            $val = (int) $runsRaw;

            return [
                'display' => (string) $val,
                'type' => $val === 0 ? 'dot' : 'run',
                'runs_value' => $val,
            ];
        }

        // 8. Parse number from post
        if (str_contains($postLower, 'no run')) {
            return [
                'display' => '0',
                'type' => 'dot',
                'runs_value' => 0,
            ];
        }
        if (preg_match('/(\d+)\s*runs?\b/i', $postLower, $m)) {
            $val = (int) $m[1];

            return [
                'display' => (string) $val,
                'type' => $val === 0 ? 'dot' : 'run',
                'runs_value' => $val,
            ];
        }

        return [
            'display' => '0',
            'type' => 'dot',
            'runs_value' => 0,
        ];
    }

    /**
     * Extract newest-first recent balls (max $limit) from commentary items.
     */
    public static function extractRecentBallsFromCommentary(array $commentaryData, int $limit = 24): array
    {
        $balls = [];
        foreach ($commentaryData as $item) {
            if (!is_array($item)) {
                continue;
            }
            $outcome = self::parseBallOutcome($item);
            $balls[] = [
                'display' => $outcome['display'],
                'label' => $outcome['display'],
                'type' => $outcome['type'],
                'runs_value' => $outcome['runs_value'],
                'over' => (string) ($item['over'] ?? $item['overs'] ?? ''),
                'ball' => (string) ($item['ball'] ?? ''),
            ];
            if (count($balls) >= $limit) {
                break;
            }
        }

        return $balls;
    }

    /**
     * Compute Win Modal Row for the favourite team (decimal odds < 2.0).
     * Returns ['team' => string, 'min_rate' => int, 'max_rate' => int] or null.
     */
    public static function computeWinModalRow(?float $homeOdds, ?float $awayOdds, string $teamAShort, string $teamBShort): ?array
    {
        if ($homeOdds === null || $awayOdds === null || $homeOdds <= 1.0 || $awayOdds <= 1.0) {
            return null;
        }

        if ($homeOdds < $awayOdds) {
            $favTeam = $teamAShort;
            $favOdds = $homeOdds;
        } elseif ($awayOdds < $homeOdds) {
            $favTeam = $teamBShort;
            $favOdds = $awayOdds;
        } else {
            return null;
        }

        if ($favOdds >= 2.0) {
            return null;
        }

        $minRate = (int) round(($favOdds - 1.0) * 100);
        $maxRate = $minRate + 2;

        return [
            'team' => $favTeam,
            'min_rate' => $minRate,
            'max_rate' => $maxRate,
        ];
    }

    /**
     * Compute Projected Score for 1st innings of limited-overs matches (ODI / T20 / T10).
     * Returns null for 2nd innings, Test/FC, or finished matches.
     */
    public static function computeProjectedScore(
        int $currentRuns,
        string $oversStr,
        string $format,
        bool $isSecondInnings,
        bool $isFinished
    ): ?array {
        if ($isSecondInnings || $isFinished) {
            return null;
        }

        $fmt = strtoupper(trim($format));
        if (str_contains($fmt, 'TEST') || str_contains($fmt, 'FIRST-CLASS') || str_contains($fmt, 'FC')) {
            return null;
        }

        if (str_contains($fmt, 'T10')) {
            $totalOvers = 10;
            $fixedRates = [8.0, 10.0, 12.0];
        } elseif (str_contains($fmt, 'ODI') || str_contains($fmt, '50') || str_contains($fmt, 'LIST A')) {
            $totalOvers = 50;
            $fixedRates = [2.0, 3.0, 4.0];
        } else {
            // Default to T20
            $totalOvers = 20;
            $fixedRates = [6.0, 8.0, 10.0];
        }

        $oversClean = trim($oversStr);
        $oversInt = 0;
        $ballsPart = 0;
        if (str_contains($oversClean, '.')) {
            [$o, $b] = explode('.', $oversClean, 2);
            $oversInt = (int) $o;
            $ballsPart = min(5, max(0, (int) $b));
        } else {
            $oversInt = (int) $oversClean;
        }

        $ballsBowled = ($oversInt * 6) + $ballsPart;
        if ($ballsBowled <= 0) {
            return null;
        }

        $totalBalls = $totalOvers * 6;
        $remainingBalls = max(0, $totalBalls - $ballsBowled);
        $oversDecimalForCalc = $ballsBowled / 6.0;
        $crr = $currentRuns / $oversDecimalForCalc;
        $crrDisplay = number_format(round($crr, 2), 2, '.', '');

        $columns = [
            [
                'rate_label' => $crrDisplay . '*',
                'is_crr' => true,
                'projected' => (int) floor($crr * $totalOvers),
            ],
        ];

        foreach ($fixedRates as $rate) {
            $columns[] = [
                'rate_label' => number_format($rate, 2, '.', ''),
                'is_crr' => false,
                'projected' => (int) floor($currentRuns + ($rate * ($remainingBalls / 6.0))),
            ];
        }

        return [
            'total_overs' => $totalOvers,
            'crr' => $crrDisplay,
            'columns' => $columns,
        ];
    }

    /**
     * Compute Key Stats sidebar data: Partnership, Last Wicket, Toss, Projected Score.
     */
    public static function computeKeyStats(
        array $match,
        array $scorecardData,
        array $liveBatters,
        string $tossText,
        ?array $projectedScore
    ): array {
        $inningsList = is_array($scorecardData['innings'] ?? null) ? $scorecardData['innings'] : [];
        $currentInning = !empty($inningsList) ? end($inningsList) : [];
        $fowList = is_array($currentInning['fall_of_wickets'] ?? null)
            ? $currentInning['fall_of_wickets']
            : (is_array($match['fall_of_wickets'] ?? null) ? $match['fall_of_wickets'] : []);
        $battingList = is_array($currentInning['batting'] ?? null) ? $currentInning['batting'] : [];

        $oversToBalls = static function (string $ov): int {
            $ov = trim($ov);
            if ($ov === '') {
                return 0;
            }
            if (str_contains($ov, '.')) {
                [$o, $b] = explode('.', $ov, 2);

                return ((int) $o * 6) + min(5, max(0, (int) $b));
            }

            return (int) $ov * 6;
        };

        $curRuns = (int) ($match['current_runs'] ?? $currentInning['runs'] ?? 0);
        $curOvers = (string) ($match['current_overs'] ?? $currentInning['overs'] ?? '');
        $curBalls = $oversToBalls($curOvers);

        // 1. Partnership
        $partRuns = null;
        $partBalls = null;
        if (empty($fowList) && ($curRuns > 0 || $curBalls > 0)) {
            $partRuns = $curRuns;
            $partBalls = $curBalls;
        } elseif (!empty($fowList) && $curRuns > 0) {
            $lastFow = end($fowList);
            $fowScoreStr = (string) ($lastFow['score'] ?? '');
            $fowRuns = (int) explode('/', $fowScoreStr)[0];
            $fowBalls = $oversToBalls((string) ($lastFow['over'] ?? $lastFow['overs'] ?? ''));
            if ($curRuns >= $fowRuns && $curBalls >= $fowBalls) {
                $partRuns = $curRuns - $fowRuns;
                $partBalls = $curBalls - $fowBalls;
            }
        }

        if ($partRuns === null && !empty($liveBatters)) {
            $sumR = 0;
            $sumB = 0;
            foreach ($liveBatters as $b) {
                $sumR += (int) ($b['runs'] ?? 0);
                $sumB += (int) ($b['balls'] ?? 0);
            }
            $partRuns = $sumR;
            $partBalls = $sumB;
        }

        $batterParts = [];
        foreach (array_slice($liveBatters, 0, 2) as $b) {
            $name = trim((string) ($b['name'] ?? ''));
            if ($name !== '') {
                $batterParts[] = "{$name} " . (int) ($b['runs'] ?? 0) . '(' . (int) ($b['balls'] ?? 0) . ')';
            }
        }

        $partnershipText = $partRuns !== null ? "{$partRuns} ({$partBalls})" : '';
        $partnershipBatters = implode(', ', $batterParts);

        // 2. Last Wicket
        $lastWicketText = 'No wicket fallen yet';
        if (!empty($fowList)) {
            $lastFow = end($fowList);
            $player = trim((string) ($lastFow['balwer'] ?? $lastFow['player'] ?? $lastFow['name'] ?? ''));
            $dismissal = trim((string) ($lastFow['batsman'] ?? $lastFow['dismissal'] ?? ''));
            $fowScore = trim((string) ($lastFow['score'] ?? ''));
            $fowOver = trim((string) ($lastFow['over'] ?? $lastFow['overs'] ?? ''));

            $runsBallsStr = '';
            if ($player !== '' && !empty($battingList)) {
                foreach ($battingList as $bat) {
                    $batName = trim((string) ($bat['name'] ?? $bat['batsman'] ?? ''));
                    if ($batName !== '' && (strcasecmp($batName, $player) === 0 || str_contains(strtolower($batName), strtolower($player)))) {
                        $r = $bat['runs'] ?? $bat['R'] ?? null;
                        $b = $bat['balls'] ?? $bat['B'] ?? null;
                        if ($r !== null && $b !== null) {
                            $runsBallsStr = "{$r}({$b})";
                        }
                        break;
                    }
                }
            }

            $parts = array_filter([$player, $dismissal, $runsBallsStr], fn ($v) => $v !== '');
            $left = implode(' ', $parts);
            $right = trim(($fowScore !== '' ? $fowScore : '') . ($fowOver !== '' ? " in {$fowOver} ov" : ''));
            if ($left !== '' && $right !== '') {
                $lastWicketText = "{$left} - {$right}";
            } elseif ($left !== '' || $right !== '') {
                $lastWicketText = $left !== '' ? $left : $right;
            }
        }

        // 3. Toss
        $tossClean = trim($tossText);
        if ($tossClean === '' || stripos($tossClean, 'yet to take place') !== false) {
            $tossClean = 'Toss awaited';
        }

        return [
            'partnership' => $partnershipText,
            'partnership_batters' => $partnershipBatters,
            'last_wicket' => $lastWicketText,
            'toss' => $tossClean,
            'projected' => $projectedScore,
        ];
    }
}
