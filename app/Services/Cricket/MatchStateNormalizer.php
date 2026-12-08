<?php

namespace App\Services\Cricket;

use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class MatchStateNormalizer
{
    public const BUCKET_LIVE = 'live';
    public const BUCKET_UPCOMING = 'upcoming';
    public const BUCKET_FINISHED = 'finished';
    public const SCORE_YET_TO_BAT = 'Yet to bat';
    public const SCORE_IN_PROGRESS = 'In Progress';

    /**
     * Keywords in state/status/match_status indicating a finished match.
     */
    private const FINISHED_STATE_KEYWORDS = [
        'complete',
        'completed',
        'finished',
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
        'rain',
        'delay',
    ];

    /**
     * Word-boundary-safe keyword check.
     * Uses str_contains for multi-word phrases and \b regex for single-word keywords.
     */
    protected static function containsKeyword(string $haystack, string $keyword): bool
    {
        if (str_contains($keyword, ' ')) {
            return str_contains($haystack, $keyword);
        }

        return (bool) preg_match('/\b' . preg_quote($keyword, '/') . '\b/i', $haystack);
    }

    /**
     * Determine if a toss string indicates the toss has not yet been decided.
     */
    protected static function isUndecidedToss(string $toss): bool
    {
        $normalized = strtolower(trim($toss));
        if ($normalized === '') {
            return true;
        }

        foreach (['undecided', 'yet to', 'not decided', 'delayed', 'await', 'pending', 'to be decided'] as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Single authoritative classifier: returns 'live', 'upcoming', or 'finished'.
     *
     * Callers SHOULD pass $archivedIds as an associative map [$id => true] for O(1) lookup.
     *
     * @param array<string, mixed> $match
     * @param array<int|string, bool|int|string> $archivedIds Associative map [$id => true] (preferred) or list of archived match IDs
     */
    public static function classify(array $match, array $archivedIds = []): string
    {
        $matchId = (string) ($match['match_id'] ?? $match['id'] ?? '');

        // Rule A — DB Archive Override (Highest Priority)
        // List fallback — O(n); prefer associative map for large datasets.
        if ($matchId !== '' && (isset($archivedIds[$matchId]) || in_array($matchId, $archivedIds, true))) {
            try {
                Log::debug('MatchStateNormalizer: archive override', ['match_id' => $matchId]);
            } catch (\Throwable) {
            }

            return self::BUCKET_FINISHED;
        }

        // Rule B — Finished / Completed Detection
        if (self::isFinished($match)) {
            return self::BUCKET_FINISHED;
        }

        // Rule C — Live Detection
        if (self::isLive($match)) {
            return self::BUCKET_LIVE;
        }

        // Rule D — Upcoming Default
        return self::BUCKET_UPCOMING;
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

        $stateFields = array_filter([$state, $status, $matchStatus, $matchDesc], fn ($v) => $v !== '');
        foreach ($stateFields as $field) {
            foreach (self::FINISHED_STATE_KEYWORDS as $kw) {
                if (self::containsKeyword($field, $kw)) {
                    return true;
                }
            }
            if (self::containsKeyword($field, 'result')
                && !str_contains($field, 'await')
                && !str_contains($field, 'pending')
                && !str_contains($field, 'yet')
            ) {
                return true;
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
        $isSecondInnings = false;
        if (is_array($match['live_inning'] ?? null)) {
            $innNo = (int) ($match['live_inning']['innings'] ?? $match['live_inning']['innings_no'] ?? $match['live_inning']['inning'] ?? 0);
            $isSecondInnings = $innNo >= 2;
        }
        if (!$isSecondInnings) {
            $scoreB = (string) ($match['score_b'] ?? $match['team_b_score'] ?? '');
            $isSecondInnings = trim($scoreB) !== '' && !self::isEmptyScore($scoreB);
        }

        $target = (int) ($match['target'] ?? $match['target_runs'] ?? 0);
        if ($target > 0 && $isSecondInnings) {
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
            try {
                Log::debug('MatchStateNormalizer: stale live timeout', ['match_id' => $match['match_id'] ?? $match['id'] ?? null]);
            } catch (\Throwable) {
            }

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

        if (preg_match('/\bday\s*\d/i', $state) || preg_match('/\bday\s*\d/i', $status)) {
            return true;
        }

        $isDelayedStart = str_contains($state, 'delayed start')
            || str_contains($state, 'start delayed')
            || str_contains($status, 'delayed start')
            || str_contains($status, 'start delayed');

        if (!$isDelayedStart) {
            foreach (self::LIVE_STATE_KEYWORDS as $kw) {
                if (($state !== '' && self::containsKeyword($state, $kw)) || ($status !== '' && self::containsKeyword($status, $kw))) {
                    return true;
                }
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

        if ($toss !== '' && !$isExplicitScheduled && !self::isUndecidedToss($toss)) {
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
        if ($bucket === self::BUCKET_FINISHED) {
            // Never default empty finished scores to "DNB" or "Yet to bat"
            return ['score_a' => $scoreA, 'score_b' => $scoreB];
        }

        if ($bucket === self::BUCKET_LIVE) {
            $hasPlayStarted = trim((string) ($match['need_run_ball'] ?? '')) !== ''
                || (int) ($match['target'] ?? $match['target_runs'] ?? 0) > 0
                || (!empty($match['live_inning']) && is_array($match['live_inning']) && !empty($match['live_inning']['runs'] ?? null));

            // 1st innings: one team has a score, the other may show "Yet to bat"
            if ($scoreA !== '' && $scoreB === '') {
                $scoreB = self::SCORE_YET_TO_BAT;
            } elseif ($scoreB !== '' && $scoreA === '') {
                $scoreA = self::SCORE_YET_TO_BAT;
            } elseif ($scoreA === '' && $scoreB === '' && $hasPlayStarted) {
                // Never render "Yet to bat" on BOTH teams when play has begun
                $scoreA = self::SCORE_IN_PROGRESS;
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
        return in_array($lower, ['', 'yet to bat', 'dnb', 'dnb - did not bat', 'did not bat', 'null', 'n/a', '-'], true);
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
            if ($score !== '' && preg_match('/^(\d+)(?:\s*[\/\-]|\s*\()/', trim($score), $m)) {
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
        if ($result !== '' && !self::isEmptyScore($result)) {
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

        if (preg_match('/Innings\s*Break|Drinks\s*Break|Lunch|Tea|Interval|Stumps/i', $status)) {
            return 'Live-Interval';
        }

        if (preg_match('/Rain|Delay|Wet\s*Outfield|Bad\s*Light|Inspection/i', $status)) {
            return 'Live-Rain';
        }

        if (preg_match('/Finished|Drawn|Abandoned|No Result|Complete|Cancell?ed/i', $status)
            || preg_match('/\bWon\s+by\b|\bWon\s*$/i', $status)
        ) {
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
     * Parse a single commentary delivery into over/ball metadata and display outcome.
     *
     * @return array{display: string, type: string, color: string, runs_value: int, overs_int: int|null, ball_in_over: int|null, overs: string, post: string, innings: string}
     */
    public static function parseBall(array $comment): array
    {
        $post = trim((string) ($comment['post'] ?? $comment['text'] ?? $comment['commentary'] ?? $comment['comm'] ?? $comment['description'] ?? $comment['title'] ?? ''));
        $oversStr = trim((string) ($comment['overs'] ?? $comment['over'] ?? ''));
        $innings = self::firstNonEmptyString([
            $comment['innings'] ?? null,
            $comment['innings_no'] ?? null,
            $comment['inning'] ?? null,
            $comment['innings_number'] ?? null,
            $comment['inn_no'] ?? null,
            $comment['innings_id'] ?? null,
            $comment['inn'] ?? null,
            $comment['current_innings'] ?? null,
        ]);

        $oversInt = null;
        $ballInOver = null;
        if ($oversStr !== '') {
            $cleanOvers = trim(str_ireplace(['overs', 'ovs', 'ov', '(', ')'], '', $oversStr));
            if (preg_match('/(\d+)\.(\d+)/', $cleanOvers, $m)) {
                $oversInt = (int) $m[1];
                $ballInOver = (int) $m[2];
                $oversStr = $m[1] . '.' . $m[2];
            } elseif (preg_match('/^(\d+)/', $cleanOvers, $m)) {
                $oversInt = (int) $m[1];
                $ballInOver = 0;
                $oversStr = $m[1];
            }
        }

        $outcome = self::parseBallOutcome($comment);

        return [
            'display' => $outcome['display'],
            'type' => $outcome['type'],
            'color' => $outcome['color'],
            'runs_value' => $outcome['runs_value'],
            'overs_int' => $oversInt,
            'ball_in_over' => $ballInOver,
            'overs' => $oversStr,
            'post' => $post,
            'innings' => $innings,
        ];
    }

    /**
     * Parse a single commentary delivery into display label, type, color, and runs_value.
     *
     * @return array{display: string, type: string, color: string, runs_value: int}
     */
    public static function parseBallOutcome(array $comment): array
    {
        $runsRaw = trim((string) ($comment['runs'] ?? $comment['run'] ?? ''));
        $post = trim((string) ($comment['post'] ?? $comment['text'] ?? $comment['commentary'] ?? $comment['comm'] ?? $comment['description'] ?? $comment['title'] ?? ''));
        $postLower = strtolower($post);

        // 1. Wicket (deterministic from API wickets map)
        if (!empty($comment['is_wicket'])) {
            $runsValue = ($runsRaw !== '' && is_numeric($runsRaw)) ? (int) $runsRaw : 0;

            return [
                'display' => $runsValue > 0 ? "W+{$runsValue}" : 'W',
                'type' => 'wicket',
                'color' => 'red',
                'runs_value' => $runsValue,
            ];
        }

        // 2. Wide
        if (str_contains($postLower, 'wide')) {
            $runsInt = ($runsRaw !== '' && is_numeric($runsRaw)) ? (int) $runsRaw : 1;
            $extra = 0;
            if ($runsInt > 1) {
                $extra = $runsInt - 1;
            } elseif (preg_match('/(\d+)\s*runs?\b/i', $postLower, $m)) {
                $extra = (int) $m[1];
            }

            return [
                'display' => $extra > 0 ? "Wd+{$extra}" : 'Wd',
                'type' => 'wide',
                'color' => 'orange',
                'runs_value' => 1 + $extra,
            ];
        }

        // 3. No ball
        if (str_contains($postLower, 'no ball') || str_contains($postLower, 'no-ball')) {
            $runsInt = ($runsRaw !== '' && is_numeric($runsRaw)) ? (int) $runsRaw : 1;
            $extra = 0;
            if ($runsInt > 1) {
                $extra = $runsInt - 1;
            } elseif (str_contains($postLower, 'four') || str_contains($postLower, '4 runs')) {
                $extra = 4;
            } elseif (str_contains($postLower, 'six') || str_contains($postLower, '6 runs')) {
                $extra = 6;
            } elseif (preg_match('/(\d+)\s*runs?\b/i', $postLower, $m)) {
                $extra = (int) $m[1];
            }

            return [
                'display' => $extra > 0 ? "Nb+{$extra}" : 'Nb',
                'type' => 'noball',
                'color' => 'orange',
                'runs_value' => 1 + $extra,
            ];
        }

        // 4. Leg bye
        if (str_contains($postLower, 'leg bye')) {
            $runsValue = 0;
            if ($runsRaw !== '' && is_numeric($runsRaw) && (int) $runsRaw > 0) {
                $runsValue = (int) $runsRaw;
            } elseif (preg_match('/(\d+)\s*(?:leg\s+byes?|runs?)\b/i', $postLower, $m)) {
                $runsValue = (int) $m[1];
            }

            return [
                'display' => $runsValue > 0 ? "{$runsValue}lb" : '1lb',
                'type' => 'legbye',
                'color' => 'light_grey',
                'runs_value' => $runsValue,
            ];
        }

        // 5. Bye (but not leg bye)
        if (str_contains($postLower, 'bye')) {
            $runsValue = 0;
            if ($runsRaw !== '' && is_numeric($runsRaw) && (int) $runsRaw > 0) {
                $runsValue = (int) $runsRaw;
            } elseif (preg_match('/(\d+)\s*(?:byes?|runs?)\b/i', $postLower, $m)) {
                $runsValue = (int) $m[1];
            }

            return [
                'display' => $runsValue > 0 ? "{$runsValue}b" : '1b',
                'type' => 'bye',
                'color' => 'light_grey',
                'runs_value' => $runsValue,
            ];
        }

        // 6. Four
        if (str_contains($postLower, 'four') || $runsRaw === '4') {
            return [
                'display' => '4',
                'type' => 'four',
                'color' => 'blue',
                'runs_value' => 4,
            ];
        }

        // 7. Six
        if (str_contains($postLower, 'six') || $runsRaw === '6') {
            return [
                'display' => '6',
                'type' => 'six',
                'color' => 'green',
                'runs_value' => 6,
            ];
        }

        // 8. Use runs field as integer
        if ($runsRaw !== '' && is_numeric($runsRaw)) {
            $val = (int) $runsRaw;

            return [
                'display' => (string) $val,
                'type' => $val === 0 ? 'dot' : 'run',
                'color' => $val === 0 ? 'grey' : 'default',
                'runs_value' => $val,
            ];
        }

        // 9. Parse number from post
        if (str_contains($postLower, 'no run')) {
            return [
                'display' => '0',
                'type' => 'dot',
                'color' => 'grey',
                'runs_value' => 0,
            ];
        }
        if (preg_match('/(\d+)\s*runs?\b/i', $postLower, $m)) {
            $val = (int) $m[1];

            return [
                'display' => (string) $val,
                'type' => $val === 0 ? 'dot' : 'run',
                'color' => $val === 0 ? 'grey' : 'default',
                'runs_value' => $val,
            ];
        }

        return [
            'display' => '0',
            'type' => 'dot',
            'color' => 'grey',
            'runs_value' => 0,
        ];
    }

    /**
     * Extract newest-first recent balls (max $limit) from commentary items.
     */
    public static function extractRecentBallsFromCommentary(array $commentaryData, int $limit = 24): array
    {
        $balls = [];
        $seen = [];
        foreach ($commentaryData as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            $parsed = self::parseBall($item);
            $ballId = trim((string) ($item['ball'] ?? $item['ball_id'] ?? $item['id'] ?? ''));
            if ($ballId !== '') {
                $dedupKey = $parsed['overs'] . '|' . $ballId . '|' . ($parsed['ball_in_over'] ?? '');
            } else {
                $dedupKey = $parsed['overs'] . '|' . $parsed['display'] . '|' . ($parsed['innings'] ?? '') . '|' . ($parsed['ball_in_over'] ?? '');
            }
            if ($dedupKey !== '|||' && isset($seen[$dedupKey])) {
                continue;
            }
            $seen[$dedupKey] = true;

            $balls[] = [
                'display' => $parsed['display'],
                'label' => $parsed['display'],
                'type' => $parsed['type'],
                'color' => $parsed['color'],
                'runs_value' => $parsed['runs_value'],
                'over' => $parsed['overs'],
                'overs_int' => $parsed['overs_int'],
                'ball_in_over' => $parsed['ball_in_over'],
                'innings' => $parsed['innings'],
                'ball' => (string) ($item['ball'] ?? ''),
            ];
            if (count($balls) >= $limit) {
                break;
            }
        }

        return $balls;
    }

    /**
     * Extract normalized list of innings arrays from scorecardData.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function extractInningsList(array $scorecardData): array
    {
        if (is_array($scorecardData['innings'] ?? null) && !empty($scorecardData['innings'])) {
            return array_values(array_filter($scorecardData['innings'], 'is_array'));
        }
        if (is_array($scorecardData['scorecard'] ?? null) && !empty($scorecardData['scorecard'])) {
            return array_values(array_filter($scorecardData['scorecard'], 'is_array'));
        }
        if (array_is_list($scorecardData) && !empty($scorecardData) && is_array($scorecardData[0] ?? null)) {
            return array_values(array_filter($scorecardData, 'is_array'));
        }

        return [];
    }

    /**
     * Extract the latest innings overs for a given side ('home' or 'away') from scorecardData.
     */
    public static function extractTeamOversFromScorecard(array $scorecardData, array $match, string $side): ?string
    {
        $inningsList = self::extractInningsList($scorecardData);
        if (empty($inningsList)) {
            return null;
        }

        $teamName = $side === 'home'
            ? (string) ($match['team_a'] ?? $match['home_team'] ?? '')
            : (string) ($match['team_b'] ?? $match['away_team'] ?? '');
        $teamShort = $side === 'home'
            ? (string) ($match['team_a_short'] ?? $match['home_team_short'] ?? '')
            : (string) ($match['team_b_short'] ?? $match['away_team_short'] ?? '');

        $matchedOvers = null;
        foreach ($inningsList as $inn) {
            $innTeam = self::firstNonEmptyString([
                $inn['batting_team'] ?? null,
                $inn['bat_team'] ?? null,
                $inn['team_name'] ?? null,
                is_string($inn['team'] ?? null) ? $inn['team'] : null,
                is_array($inn['team'] ?? null) ? ($inn['team']['name'] ?? $inn['team']['short_name'] ?? null) : null,
            ]);
            if ($innTeam === '' || !self::teamMatchesInning($innTeam, $teamName, $teamShort)) {
                continue;
            }
            $rawOvers = self::firstNonEmptyString([
                $inn['overs'] ?? null,
                $inn['over'] ?? null,
                $inn['total_overs'] ?? null,
                is_array($inn['team'] ?? null) ? ($inn['team']['overs'] ?? $inn['team']['over'] ?? null) : null,
            ]);
            $clean = trim(str_ireplace(['overs', 'ovs', 'ov', '(', ')'], '', $rawOvers));
            if ($clean !== '' && is_numeric($clean) && (float) $clean > 0) {
                $matchedOvers = $clean;
            }
        }

        return $matchedOvers;
    }

    /**
     * Filter commentary items to only the current innings.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function filterCommentaryToCurrentInnings(
        array $commentaryData,
        ?string $currentInnings = null,
        array $scorecardData = [],
        array $match = []
    ): array {
        $items = array_values(array_filter($commentaryData, 'is_array'));
        if (empty($items)) {
            return [];
        }

        $inningsList = self::extractInningsList($scorecardData);
        $targetInnings = $currentInnings !== null && trim($currentInnings) !== '' ? trim($currentInnings) : null;
        if ($targetInnings === null && !empty($inningsList)) {
            $lastInn = end($inningsList);
            $innNo = self::firstNonEmptyString([
                $lastInn['innings_no'] ?? null,
                $lastInn['inning'] ?? null,
                $lastInn['innings'] ?? null,
                $lastInn['number'] ?? null,
                $lastInn['innings_number'] ?? null,
                $lastInn['inn_no'] ?? null,
            ]);
            $targetInnings = $innNo !== '' ? $innNo : (string) count($inningsList);
        }
        if ($targetInnings === null && is_array($match['live_inning'] ?? null)) {
            $innNo = self::firstNonEmptyString([
                $match['live_inning']['innings'] ?? null,
                $match['live_inning']['innings_no'] ?? null,
                $match['live_inning']['inning'] ?? null,
            ]);
            if ($innNo !== '') {
                $targetInnings = $innNo;
            }
        }

        // 1. If any commentary item has an innings field, filter strictly by targetInnings
        $hasInningsInfo = false;
        foreach ($items as $item) {
            $inn = self::firstNonEmptyString([
                $item['innings'] ?? null,
                $item['innings_no'] ?? null,
                $item['inning'] ?? null,
                $item['innings_number'] ?? null,
                $item['inn_no'] ?? null,
                $item['innings_id'] ?? null,
                $item['inn'] ?? null,
                $item['current_innings'] ?? null,
            ]);
            if ($inn !== '') {
                $hasInningsInfo = true;
                break;
            }
        }

        if ($hasInningsInfo && $targetInnings !== null) {
            return array_values(array_filter($items, static function (array $item) use ($targetInnings): bool {
                $inn = self::firstNonEmptyString([
                    $item['innings'] ?? null,
                    $item['innings_no'] ?? null,
                    $item['inning'] ?? null,
                    $item['innings_number'] ?? null,
                    $item['inn_no'] ?? null,
                    $item['innings_id'] ?? null,
                    $item['inn'] ?? null,
                    $item['current_innings'] ?? null,
                ]);

                return $inn === $targetInnings;
            }));
        }

        // 2. Try filtering by batting team if commentary has batting_team / bat_team / team_name
        if (!empty($inningsList)) {
            $lastInn = end($inningsList);
            $curBatTeam = self::firstNonEmptyString([
                $lastInn['batting_team'] ?? null,
                $lastInn['bat_team'] ?? null,
                $lastInn['team_name'] ?? null,
                is_string($lastInn['team'] ?? null) ? $lastInn['team'] : null,
            ]);
            if ($curBatTeam !== '') {
                $teamMatched = array_values(array_filter($items, static function (array $item) use ($curBatTeam): bool {
                    $itemTeam = self::firstNonEmptyString([
                        $item['batting_team'] ?? null,
                        $item['bat_team'] ?? null,
                        $item['team_name'] ?? null,
                        is_string($item['team'] ?? null) ? $item['team'] : null,
                    ]);

                    return $itemTeam !== '' && self::teamMatchesInning($itemTeam, $curBatTeam, '');
                }));
                if (!empty($teamMatched)) {
                    return $teamMatched;
                }
            }
        }

        // 3. Over-reset detection when no innings field exists
        $extractOverFloat = static function (array $item): ?float {
            $raw = trim((string) ($item['overs'] ?? $item['over'] ?? ''));
            if ($raw === '') {
                return null;
            }
            $clean = trim(str_ireplace(['overs', 'ovs', 'ov', '(', ')'], '', $raw));
            if (preg_match('/(\d+(?:\.\d+)?)/', $clean, $m)) {
                return (float) $m[1];
            }

            return null;
        };

        $oversList = array_map($extractOverFloat, $items);
        $validOvers = array_values(array_filter($oversList, static fn ($v) => $v !== null));
        if (count($validOvers) >= 2) {
            $isNewestFirst = $validOvers[0] > $validOvers[count($validOvers) - 1];
            $orderedIndices = $isNewestFirst ? array_reverse(array_keys($items)) : array_keys($items);

            $prevOver = null;
            $lastBreakPos = null;
            foreach ($orderedIndices as $pos => $origIdx) {
                $ov = $oversList[$origIdx];
                if ($ov === null) {
                    continue;
                }
                if ($prevOver !== null && ($prevOver - $ov) > 5.0) {
                    $lastBreakPos = $pos;
                }
                $prevOver = $ov;
            }

            if ($lastBreakPos !== null) {
                $keptIndices = array_slice($orderedIndices, $lastBreakPos);
                if ($isNewestFirst) {
                    $keptIndices = array_reverse($keptIndices);
                }

                return array_values(array_map(static fn (int $idx): array => $items[$idx], $keptIndices));
            }
        }

        // 4. Last resort: if 2nd+ innings and we know current batting team's overs, drop balls beyond curOvers + 1
        if ($targetInnings !== null && (int) $targetInnings >= 2 && !empty($inningsList)) {
            $lastInn = end($inningsList);
            $curOvStr = self::firstNonEmptyString([$lastInn['overs'] ?? null, $lastInn['over'] ?? null]);
            $curOvFloat = is_numeric($curOvStr) ? (float) $curOvStr : 0.0;
            if ($curOvFloat > 0) {
                return array_values(array_filter($items, static function (array $item) use ($extractOverFloat, $curOvFloat): bool {
                    $ov = $extractOverFloat($item);

                    return $ov === null || $ov <= ($curOvFloat + 1.0);
                }));
            }
        }

        return $items;
    }

    /**
     * Format a team's score with overs in "156/4 (38.4)" format, never appending "(0)" or "(0.0)".
     */
    public static function formatScoreWithOvers(
        string $score,
        array $match,
        string $side = 'home',
        array $commentaryData = [],
        ?string $explicitOvers = null,
        array $scorecardData = []
    ): string {
        $score = trim($score);
        if ($score === '') {
            return '';
        }

        if ($explicitOvers !== null) {
            $explicitClean = trim(str_ireplace(['overs', 'ovs', 'ov', '(', ')'], '', $explicitOvers));
            if ($explicitClean !== '' && is_numeric($explicitClean) && (float) $explicitClean > 0) {
                if (preg_match('/\(([\d.]+)\)\s*$/', $score)) {
                    return $score;
                }

                return "{$score} ({$explicitClean})";
            }
        }

        // If score already has non-zero overs in parentheses, keep it
        if (preg_match('/\(([\d.]+)\)/', $score, $m) && (float) $m[1] > 0) {
            return $score;
        }

        $overs = '';

        // 1. Try per-team overs from scorecardData (or $match['scorecard'])
        $scSource = !empty($scorecardData) ? $scorecardData : (is_array($match['scorecard'] ?? null) ? $match['scorecard'] : []);
        if (!empty($scSource)) {
            $scOvers = self::extractTeamOversFromScorecard($scSource, $match, $side);
            if ($scOvers !== null) {
                $overs = $scOvers;
            }
        }

        // 2. Try event_service_home / event_service_away ONLY for this side
        if ($overs === '') {
            $serviceField = $side === 'home'
                ? (string) ($match['event_service_home'] ?? '')
                : (string) ($match['event_service_away'] ?? '');
            if ($serviceField !== '' && preg_match('/\(([\d.]+)\)/', $serviceField, $m) && (float) $m[1] > 0) {
                $overs = $m[1];
            }
        }

        // 3. Fallback to filtered commentary ONLY if this side is the current batting team (or no scorecard exists)
        if ($overs === '' && !empty($commentaryData)) {
            $filtered = self::filterCommentaryToCurrentInnings($commentaryData, null, $scSource, $match);
            $inningsList = self::extractInningsList($scSource);
            $canUseComm = empty($inningsList);
            if (!$canUseComm) {
                $lastInn = end($inningsList);
                $curBatTeam = self::firstNonEmptyString([
                    $lastInn['batting_team'] ?? null,
                    $lastInn['bat_team'] ?? null,
                    $lastInn['team_name'] ?? null,
                ]);
                $teamName = $side === 'home' ? (string) ($match['team_a'] ?? '') : (string) ($match['team_b'] ?? '');
                $teamShort = $side === 'home' ? (string) ($match['team_a_short'] ?? '') : (string) ($match['team_b_short'] ?? '');
                $canUseComm = $curBatTeam !== '' && self::teamMatchesInning($curBatTeam, $teamName, $teamShort);
            }
            if ($canUseComm && !empty($filtered)) {
                $first = reset($filtered);
                if (is_array($first)) {
                    $commOver = trim((string) ($first['overs'] ?? $first['over'] ?? ''));
                    if ($commOver !== '' && is_numeric($commOver) && (float) $commOver > 0) {
                        $overs = $commOver;
                    }
                }
            }
        }

        return $overs !== '' ? "{$score} ({$overs})" : $score;
    }

    /**
     * Build grouped recent balls strip (oldest to newest, grouped by over with separators and hollow circles).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function buildRecentBallsGrouped(
        array $commentaryData,
        int $limit = 12,
        ?string $currentInnings = null,
        array $scorecardData = [],
        array $match = []
    ): array {
        $filteredCommentary = self::filterCommentaryToCurrentInnings($commentaryData, $currentInnings, $scorecardData, $match);
        if (empty($filteredCommentary)) {
            return [];
        }

        $newestFirst = self::extractRecentBallsFromCommentary($filteredCommentary, $limit);
        if (empty($newestFirst)) {
            return [];
        }

        // Order left to right: Oldest to Newest
        $chronological = array_reverse($newestFirst);

        $grouped = [];
        $prevOver = null;
        $lastOver = null;
        $lastOverLegalBalls = 0;

        foreach ($chronological as $ball) {
            $overInt = $ball['overs_int'] ?? null;

            if ($overInt !== null && $overInt !== $prevOver) {
                $grouped[] = [
                    'kind' => 'over_label',
                    'over' => $overInt,
                    'label' => "Over {$overInt}",
                ];
                $lastOverLegalBalls = 0;
            }

            $grouped[] = array_merge($ball, ['kind' => 'ball']);

            if ($overInt !== null) {
                $prevOver = $overInt;
                $lastOver = $overInt;
                if (!in_array($ball['type'], ['wide', 'noball'], true)) {
                    $lastOverLegalBalls++;
                }
            }
        }

        // If current (newest) over is incomplete, append hollow circles for remaining legal balls
        $isFinishedMatch = self::classify($match) === self::BUCKET_FINISHED;
        if (!$isFinishedMatch && $lastOver !== null && $lastOverLegalBalls > 0 && $lastOverLegalBalls < 6) {
            $remaining = 6 - $lastOverLegalBalls;
            for ($i = 0; $i < $remaining; $i++) {
                $grouped[] = ['kind' => 'empty'];
            }
        }

        return $grouped;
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

        // Note: "rate" = (odds - 1) * 100 = net profit % on stake (payout rate), not implied probability.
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
        bool $isFinished,
        array $match = []
    ): ?array {
        if (!empty($match) && is_array($match['live_inning'] ?? null)) {
            $innNo = (int) ($match['live_inning']['innings'] ?? $match['live_inning']['innings_no'] ?? $match['live_inning']['inning'] ?? 0);
            $isSecondInnings = $isSecondInnings || $innNo >= 2;
        }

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

        if (empty($fowList)) {
            $wicketsSource = is_array($match['wickets'] ?? null)
                ? $match['wickets']
                : (is_array($scorecardData['wickets'] ?? null) ? $scorecardData['wickets'] : []);
            if (!empty($wicketsSource)) {
                if (array_is_list($wicketsSource)) {
                    $fowList = $wicketsSource;
                } else {
                    foreach (array_reverse($wicketsSource, true) as $innWickets) {
                        if (is_array($innWickets) && !empty($innWickets)) {
                            $fowList = $innWickets;
                            break;
                        }
                    }
                }
            }
        }
        $battingList = is_array($currentInning['batting'] ?? null) ? $currentInning['batting'] : [];

        $curRuns = (int) ($currentInning['runs'] ?? $match['current_runs'] ?? 0);
        $curOvers = (string) ($currentInning['overs'] ?? $match['current_overs'] ?? '');
        $curBalls = self::oversToBalls($curOvers);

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
            $fowBalls = self::oversToBalls((string) ($lastFow['over'] ?? $lastFow['overs'] ?? ''));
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

        $partnershipText = $partRuns !== null ? "{$partRuns} (" . ($partBalls ?? 0) . ")" : '';
        $partnershipBatters = implode(', ', $batterParts);

        // 2. Last Wicket
        $lastWicketText = 'No wicket fallen yet';
        if (!empty($fowList)) {
            $lastFow = end($fowList);
            $maxBalls = -1;
            foreach ($fowList as $fowItem) {
                if (!is_array($fowItem)) {
                    continue;
                }
                $ovRaw = trim((string) ($fowItem['over'] ?? $fowItem['overs'] ?? $fowItem['fall'] ?? ''));
                $ovClean = trim((string) preg_replace('/\s*ov\s*$/i', '', $ovRaw));
                $balls = self::oversToBalls($ovClean);
                if ($balls > $maxBalls) {
                    $maxBalls = $balls;
                    $lastFow = $fowItem;
                }
            }

            $player = trim((string) ($lastFow['balwer'] ?? $lastFow['player'] ?? $lastFow['name'] ?? ''));
            $dismissal = trim((string) ($lastFow['batsman'] ?? $lastFow['dismissal'] ?? ''));
            $fowScore = trim((string) ($lastFow['score'] ?? ''));
            $fowOverRaw = trim((string) ($lastFow['over'] ?? $lastFow['overs'] ?? $lastFow['fall'] ?? ''));
            $fowOver = trim((string) preg_replace('/\s*ov\s*$/i', '', $fowOverRaw));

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
                $lastWicketText = "OUT ! {$left} - {$right}";
            } elseif ($left !== '' || $right !== '') {
                $lastWicketText = $left !== '' ? "OUT ! {$left}" : $right;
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

    /**
     * Convert an overs string (e.g. "28.5") to total balls bowled.
     */
    public static function oversToBalls(string $ov): int
    {
        $ov = trim($ov);
        if ($ov === '') {
            return 0;
        }
        if (str_contains($ov, '.')) {
            [$o, $b] = explode('.', $ov, 2);

            return ((int) $o * 6) + min(5, max(0, (int) $b));
        }

        return (int) $ov * 6;
    }

    /**
     * Compute Required Run Rate (RRR) and Need details for 2nd innings live limited-overs matches.
     *
     * @return array{runs_needed:int,pending_balls:int,pending_overs:string,rrr:string,target:int,current_runs:int}|null
     */
    public static function computeRequiredRunRate(array $match, array $scorecardData = []): ?array
    {
        $format = strtoupper(trim((string) ($match['format'] ?? $match['match_type'] ?? $match['matchs'] ?? '')));
        $totalOvers = match (true) {
            str_contains($format, 'T10') => 10,
            str_contains($format, 'T20') || str_contains($format, 'IPL') || str_contains($format, 'IT20') => 20,
            str_contains($format, 'ODI') || str_contains($format, 'LIST A') => 50,
            default => null,
        };

        if ($totalOvers === null) {
            return null;
        }

        $homeScoreRaw = (string) ($match['score_a'] ?? $match['home_final_result'] ?? '');
        $inningsList = is_array($scorecardData['innings'] ?? null) ? $scorecardData['innings'] : [];
        if (!empty($inningsList)) {
            $firstInn = $inningsList[0] ?? [];
            $firstBatTeam = (string) ($firstInn['batting_team'] ?? $firstInn['bat_team'] ?? $firstInn['team_name'] ?? '');
            $teamA = (string) ($match['team_a'] ?? '');
            $teamAShort = (string) ($match['team_a_short'] ?? '');
            if ($firstBatTeam !== '' && !self::teamMatchesInning($firstBatTeam, $teamA, $teamAShort)) {
                $homeScoreRaw = (string) ($match['score_b'] ?? '');
            }
        }
        if (!preg_match('/^\s*(\d+)/', $homeScoreRaw, $hm)) {
            return null;
        }
        $homeRuns = (int) $hm[1];
        $target = $homeRuns + 1;

        $lastInning = !empty($inningsList) ? end($inningsList) : [];

        $currentRuns = null;
        if (isset($lastInning['runs']) && is_numeric($lastInning['runs'])) {
            $currentRuns = (int) $lastInning['runs'];
        } else {
            $awayScoreRaw = (string) ($match['score_b'] ?? $match['away_final_result'] ?? '');
            if (preg_match('/^\s*(\d+)/', $awayScoreRaw, $am)) {
                $currentRuns = (int) $am[1];
            }
        }

        if ($currentRuns === null) {
            return null;
        }

        $runsNeeded = $target - $currentRuns;
        if ($runsNeeded <= 0) {
            return null;
        }

        $curOvers = (string) ($lastInning['overs'] ?? $match['overs_b'] ?? $match['current_overs'] ?? '');
        $ballsBowled = self::oversToBalls($curOvers);
        $totalBalls = $totalOvers * 6;
        $pendingBalls = $totalBalls - $ballsBowled;

        if ($pendingBalls <= 0) {
            return [
                'runs_needed' => $runsNeeded,
                'pending_balls' => 0,
                'pending_overs' => '0.0',
                'rrr' => '-',
                'target' => $target,
                'current_runs' => $currentRuns,
            ];
        }

        $pendingOvers = floor($pendingBalls / 6) . '.' . ($pendingBalls % 6);
        $rrrVal = $runsNeeded / ($pendingBalls / 6.0);
        $rrrFormatted = number_format($rrrVal, 2, '.', '');

        $displayRunsNeeded = $runsNeeded;
        $displayPendingOvers = $pendingOvers;

        $statusInfo = (string) ($match['event_status_info'] ?? $match['status_note'] ?? '');
        if ($statusInfo !== '' && preg_match('/need\s+(\d+)\s+runs?\s+from\s+([\d.]+)\s+overs?/i', $statusInfo, $sm)) {
            $parsedRuns = (int) $sm[1];
            $parsedOvers = $sm[2];
            if (abs($parsedRuns - $runsNeeded) <= 1) {
                $displayRunsNeeded = $parsedRuns;
                $displayPendingOvers = $parsedOvers;
            }
        }

        return [
            'runs_needed' => $displayRunsNeeded,
            'pending_balls' => $pendingBalls,
            'pending_overs' => $displayPendingOvers,
            'rrr' => $rrrFormatted,
            'target' => $target,
            'current_runs' => $currentRuns,
        ];
    }
}
