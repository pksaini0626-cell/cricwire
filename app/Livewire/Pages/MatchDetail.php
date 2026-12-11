<?php

namespace App\Livewire\Pages;

use App\Helpers\CricketMatchFormatter;
use App\Helpers\CricketSlugHelper;
use App\Http\Controllers\Cricket\CompletedMatchController;
<<<<<<< HEAD
=======
use App\Http\Controllers\Cricket\SessionController;
>>>>>>> 6961488 (Remove exposed Google OAuth client ID from .envproduction)
use App\Models\ManagedMatch;
use App\Models\NewsArticle;
use App\Services\Cricket\ApiCricketService;
use App\Services\Cricket\CricketLiveApiService;
use App\Services\Cricket\CricketUrlService;
use App\Services\Cricket\MatchStateNormalizer;
use App\Services\Seo\CricketSeoService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Js;
use Livewire\Component;

class MatchDetail extends Component
{
    private const ALLOWED_TABS = ['commentary', 'scorecard', 'info', 'pointstable'];

    public string|int $matchId;
    public string $tab = 'commentary';
    public ?string $seriesSlug = null;
    public ?string $matchSlug = null;
    public bool $isCompleted = false;
    public array $recentBalls = [];
    public int $commentaryLimit = 50;

    public function mount(
        string|int|null $matchId = null,
        ?string $tab = 'commentary',
        ?string $seriesSlug = null,
        ?string $matchSlug = null
    ): void {
        $this->seriesSlug = $seriesSlug;
        $this->matchSlug = $matchSlug;

        $resolved = !empty($matchSlug) ? CricketSlugHelper::extractMatchId($matchSlug) : null;
        if (!$resolved) {
            $resolved = CricketUrlService::resolveMatchId($matchSlug ?: $matchId);
        }

        $finalId = $resolved ?? $matchId;
        if (empty($finalId) || !is_numeric($finalId) || (int) $finalId <= 0) {
            abort(404, 'Match not found.');
        }
        $this->matchId = (int) $finalId;

        $requestedTab = strtolower(trim((string) $tab));
        if (!in_array($requestedTab, self::ALLOWED_TABS, true)) {
            $requestedTab = CricketUrlService::normalizeTab($tab);
            if (!in_array($requestedTab, self::ALLOWED_TABS, true)) {
                $requestedTab = 'commentary';
            }
        }
        $this->tab = $requestedTab;

        $isCrawler = request()->attributes->get('is_search_crawler') || app()->bound('crawler_read_only_mode');
        if (!$isCrawler) {
            Cache::put("watching:match:{$this->matchId}", now()->timestamp, 45);
            Cache::put('active_site_visitor', now()->timestamp, 120);
        }
    }

    public function loadMoreCommentary(): void
    {
        $this->commentaryLimit += 50;
    }

    public function setTab(string $tab): void
    {
        $cleanTab = strtolower(trim($tab));
        if (!in_array($cleanTab, self::ALLOWED_TABS, true)) {
            $cleanTab = 'commentary';
        }
        $this->tab = $cleanTab;

        if ($this->seriesSlug && $this->matchSlug) {
            $url = route('match.detail', [
                'seriesSlug' => $this->seriesSlug,
                'tab' => $cleanTab,
                'matchSlug' => $this->matchSlug,
            ]);
            $this->js('window.history.replaceState({}, "", ' . Js::from($url) . ');');
        }
    }

    public function render(CricketLiveApiService $apiService)
    {
        $managed = ManagedMatch::where('match_id', $this->matchId)->first();
        if ($managed && !$managed->is_covered) {
            abort(404, 'Match not found or coverage skipped.');
        }

        $match = $this->loadPayload($apiService);
        $loadFailed = empty($match) && !$managed;
        if ($loadFailed) {
            Log::warning('MatchDetail: empty payload and no ManagedMatch record', ['match_id' => $this->matchId]);
            $seoData = [
                'title' => 'Match Not Available | Cricwire',
                'robots' => 'noindex, nofollow',
            ];

            $statusInfo = trim((string) ($match['event_status_info'] ?? $match['status_note'] ?? ''));
        $rrrData = ($isLive && $isSecondInnings) ? MatchStateNormalizer::computeRequiredRunRate($match, $scorecardData) : null;

        $inningsList = is_array($scorecardData['innings'] ?? null) ? $scorecardData['innings'] : [];
        $lastInning = !empty($inningsList) ? end($inningsList) : [];
        $battingTeamName = trim((string) ($lastInning['batting_team'] ?? ($isSecondInnings ? $teamBName : $teamAName)));

        $isAwayBatting = $isSecondInnings;
        if ($battingTeamName !== '') {
            if (stripos($battingTeamName, $teamBName) !== false || ($teamBShort !== '' && strcasecmp($battingTeamName, $teamBShort) === 0)) {
                $isAwayBatting = true;
            } elseif (stripos($battingTeamName, $teamAName) !== false || ($teamAShort !== '' && strcasecmp($battingTeamName, $teamAShort) === 0)) {
                $isAwayBatting = false;
            }
        }

        $rawRR = trim((string) ($isAwayBatting ? ($match['away_rr'] ?? '') : ($match['home_rr'] ?? '')));
        $currentRR = ($rawRR !== '' && $rawRR !== '0' && $rawRR !== '0.00' && (float) $rawRR > 0) ? $rawRR : null;
        $currentRRLabel = ($isAwayBatting ? $teamBShort : $teamAShort) . ' RR';

        $needText = '';
        if ($isLive && $isSecondInnings) {
            if ($statusInfo !== '' && stripos($statusInfo, 'need') !== false) {
                $needText = $statusInfo;
            } elseif ($rrrData !== null) {
                $displayTeam = $battingTeamName !== '' ? $battingTeamName : $teamBName;
                $needText = "{$displayTeam} need {$rrrData['runs_needed']} runs from {$rrrData['pending_overs']} overs.";
            }
        }

        return view('livewire.pages.match-detail', [
                'loadFailed' => true,
                'match' => [],
                'matchFacts' => [],
                'scorecardData' => [],
                'commentaryData' => [],
                'commentaryLimit' => $this->commentaryLimit,
                'pointsTable' => [],
                'liveBatters' => [],
                'liveBowlers' => [],
                'partnershipText' => '',
                'recentBalls' => [],
                'lastBallLabel' => '•',
                'isNoBall' => false,
                'tossState' => ['show_toss_banner' => false, 'toss_text' => ''],
                'isLive' => false,
                'isFinished' => false,
                'currentMatches' => [],
                'latestNews' => collect(),
                'isUpcoming' => false,
                'isSecondInnings' => false,
                'runNeeded' => null,
                'overPending' => null,
                'predicted8' => null,
                'predicted9' => null,
                'projectedScore' => null,
                'winModalRow' => null,
                'keyStats' => [],
                'pollSeconds' => 0,
                'teamAName' => 'Team A',
                'teamBName' => 'Team B',
                'teamAShort' => 'TBA',
                'teamBShort' => 'TBB',
                'scoreA' => '',
                'scoreB' => '',
                'winPctA' => null,
                'winPctB' => null,
                'hasWinProb' => false,
                'favTeam' => '',
                'minRate' => '-',
                'maxRate' => '-',
                'hasOdds' => false,
                'hasValidSession' => false,
                'sessionOver' => null,
                'sessionMin' => '-',
                'sessionMax' => '-',
                'seoData' => $seoData,
            ])->layout('components.layouts.app', [
                'seoData' => $seoData,
                'title' => $seoData['title'],
            ]);
        }

        // Live detection: event_live === "1" ALWAYS means the match is currently live
        $isEventLive = (string) ($match['event_live'] ?? '0') === '1' || ($match['is_live'] ?? false) === true;

        $state = strtolower((string) ($match['state'] ?? $match['status'] ?? $match['match_status'] ?? ''));
        $result = trim((string) ($match['result'] ?? ''));
        $completedKeywords = ['finished', 'complete', 'completed', 'won', 'abandoned', 'no result', 'draw', 'tie'];

        $isCompletedStatus = in_array($state, ['finished', 'completed', 'complete', '3'], true);
        foreach ($completedKeywords as $kw) {
            if (!$isCompletedStatus && str_contains($state, $kw)) {
                $isCompletedStatus = true;
            }
        }

        $isCompletedResult = false;
        if ($result !== '') {
            $resLower = strtolower($result);
            foreach ($completedKeywords as $kw) {
                if (str_contains($resLower, $kw)) {
                    $isCompletedResult = true;
                    break;
                }
            }
        }

<<<<<<< HEAD
        $completion = CricketLiveApiService::detectMatchCompletion($match, $match['scorecard'] ?? []);
        if ($isEventLive) {
            $this->isCompleted = false;
        } else {
            $this->isCompleted = $isCompletedStatus
                || $isCompletedResult
                || !empty($completion['is_completed'])
                || CompletedMatchController::isFinishedMatch($match)
                || $apiService->isFinishedMatch($this->matchId);
        }

        $scorecardData = is_array($match['scorecard'] ?? null) ? $match['scorecard'] : [];
        $commentaryData = is_array($match['commentary'] ?? null) ? $match['commentary'] : [];
        $matchFacts = is_array($match['facts'] ?? null) ? $match['facts'] : [];
=======
        $completion = CricketLiveApiService::detectMatchCompletion($match, $scorecard ?? []);
        $this->isCompleted = $isCompletedStatus || $isCompletedResult || $completion['is_completed'] || CompletedMatchController::isFinishedMatch($match) || $apiService->isFinishedMatch($this->matchId);
>>>>>>> 6961488 (Remove exposed Google OAuth client ID from .envproduction)

        if ($this->isCompleted) {
            $match['is_live'] = false;
            $match['match_status'] = 'Finished';
<<<<<<< HEAD
            try {
                $finishedPayload = app(\App\Http\Controllers\Cricket\FinishedMatchController::class)->getOrArchive($this->matchId, $match);
                if (is_array($finishedPayload) && !empty($finishedPayload)) {
=======
            $finalLabel = $completion['status_label'] ?: ($match['result'] ?? 'Completed');
            if (preg_match('/^(match in progress|live|ball in progress|in progress)$/i', trim((string) ($match['result'] ?? '')))) {
                $match['result'] = $finalLabel;
            }
            if (empty($match['result'])) {
                $match['result'] = $finalLabel;
            }
        }

        // Pre-Match & Playing XI Archived Lookups (0 Upstream API calls!)
        $preMatchData = $apiService->getPreMatchArchivedData($this->matchId);
        $archivedXI = $apiService->getArchivedPlayingXI($this->matchId);

        if ($preMatchData) {
            if (empty($matchFacts) && !empty($preMatchData['facts'])) {
                $matchFacts = $preMatchData['facts'];
            }
            if (empty($match['venue']) && !empty($preMatchData['venue'])) {
                $match['venue'] = $preMatchData['venue'];
            }
            if (empty($match['toss']) && !empty($preMatchData['toss'])) {
                $match['toss'] = $preMatchData['toss'];
            }
        }

        // When match is completed, delegate to CompletedMatchController (DB-first JSON, 0 API calls on repeat) and disable commentary
        if ($this->isCompleted) {
            $this->commentaryUnavailable = true;
            $commentaryData = [];

            try {
                $finishedPayload = app(CompletedMatchController::class)->getOrStoreFinishedMatch($this->matchId, $match);
                if (!empty($finishedPayload)) {
>>>>>>> 6961488 (Remove exposed Google OAuth client ID from .envproduction)
                    $match = array_merge($match, $finishedPayload);
                    if (!empty($finishedPayload['scorecard']) && is_array($finishedPayload['scorecard'])) {
                        $scorecardData = $finishedPayload['scorecard'];
                    }
<<<<<<< HEAD
                    if (!empty($finishedPayload['facts']) && is_array($finishedPayload['facts'])) {
                        $matchFacts = array_merge($matchFacts, $finishedPayload['facts']);
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('MatchDetail: FinishedMatchController::getOrArchive failed', [
                    'match_id' => $this->matchId,
                    'error' => $e->getMessage(),
                ]);
=======
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error("Failed loading finished match {$this->matchId}: " . $e->getMessage());
>>>>>>> 6961488 (Remove exposed Google OAuth client ID from .envproduction)
            }
        } else {
            if (empty($scorecardData)) {
                try {
                    $scRes = $apiService->getScorecard($this->matchId);
                    $scorecardData = is_array($scRes['innings'] ?? null) ? $scRes['innings'] : (is_array($scRes) ? $scRes : []);
                } catch (\Throwable $e) {
                    Log::warning('MatchDetail: getScorecard failed', ['match_id' => $this->matchId, 'error' => $e->getMessage()]);
                    $scorecardData = [];
                }
            }

            if (empty($commentaryData) && !$apiService->isHardStopActive()) {
                try {
                    $commRes = $apiService->getCommentary($this->matchId);
                    if (is_array($commRes) && !empty($commRes)) {
                        $match = $apiService->applyCommentaryToPayload($match, $commRes);
                        $commentaryData = is_array($match['commentary'] ?? null)
                            ? $match['commentary']
                            : (is_array($commRes['commentary'] ?? null) ? $commRes['commentary'] : []);
                    }
                } catch (\Throwable $e) {
                    Log::warning('MatchDetail: getCommentary failed', ['match_id' => $this->matchId, 'error' => $e->getMessage()]);
                    $commentaryData = [];
                }
            }
        }

        if (empty($matchFacts)) {
            try {
                $fetchedFacts = Cache::remember("match_detail:facts:{$this->matchId}", 60, function () use ($apiService, $match) {
                    return $apiService->getMatchFacts($this->matchId, $match);
                });
                if (is_array($fetchedFacts) && !empty($fetchedFacts)) {
                    $matchFacts = $fetchedFacts;
                }
            } catch (\Throwable $e) {
                Log::warning('MatchDetail: getMatchFacts failed', ['match_id' => $this->matchId, 'error' => $e->getMessage()]);
            }
        }

        $tossState = $apiService->resolveTossDisplayState($match, $matchFacts);

        // Live batters (support both 'name' and 'player')
        $rawBatters = $match['batters'] ?? $match['live_batters'] ?? $match['batsman'] ?? [];
        $liveBatters = [];
        if (is_array($rawBatters)) {
            foreach ($rawBatters as $b) {
                if (!is_array($b)) {
                    continue;
                }
                $bName = trim((string) ($b['name'] ?? $b['player'] ?? $b['batsman'] ?? $b['batsman_name'] ?? ''));
                if ($bName === '' || $bName === '-') {
                    continue;
                }
                $liveBatters[] = [
                    'name' => $bName,
                    'runs' => (int) ($b['runs'] ?? $b['run'] ?? $b['r'] ?? 0),
                    'balls' => (int) ($b['balls'] ?? $b['ball'] ?? $b['b'] ?? 0),
                    'fours' => (int) ($b['fours'] ?? $b['4s'] ?? 0),
                    'sixes' => (int) ($b['sixes'] ?? $b['6s'] ?? 0),
                    'strike_rate' => (string) ($b['strike_rate'] ?? $b['sr'] ?? '0.00'),
                ];
            }
        }

        // Live bowlers (support both 'name' and 'player')
        $rawBowlers = $match['bowler'] ?? $match['live_bowlers'] ?? $match['live_bowler'] ?? [];
        $liveBowlers = [];
        if (is_array($rawBowlers)) {
            if (isset($rawBowlers['name']) || isset($rawBowlers['player'])) {
                $rawBowlers = [$rawBowlers];
            }
            foreach ($rawBowlers as $idx => $b) {
                if (!is_array($b)) {
                    continue;
                }
                $bwName = trim((string) ($b['name'] ?? $b['player'] ?? $b['bowler'] ?? $b['bowler_name'] ?? ''));
                if ($bwName === '' || $bwName === '-') {
                    continue;
                }
                $liveBowlers[] = [
                    'name' => $bwName,
                    'overs' => CricketMatchFormatter::normalizeOvers($b['overs'] ?? $b['over'] ?? $b['o'] ?? '0.0'),
                    'maidens' => (int) ($b['maidens'] ?? $b['maiden'] ?? $b['m'] ?? 0),
                    'runs' => (int) ($b['runs'] ?? $b['run'] ?? $b['r'] ?? 0),
                    'wickets' => (int) ($b['wickets'] ?? $b['wicket'] ?? $b['w'] ?? 0),
                    'economy' => (string) ($b['economy'] ?? $b['eco'] ?? $b['er'] ?? '0.00'),
                    'is_current' => $idx === 0,
                ];
            }
        }

        // Current innings detection from scorecardData
        $inningsList = MatchStateNormalizer::extractInningsList($scorecardData);
        $currentInnings = null;
        if (!empty($inningsList)) {
            $lastInn = end($inningsList);
            $innNo = trim((string) ($lastInn['innings_no'] ?? $lastInn['inning'] ?? $lastInn['innings'] ?? $lastInn['number'] ?? ''));
            $currentInnings = $innNo !== '' ? $innNo : (string) count($inningsList);
        }

        // Recent balls (last 12 balls, oldest to newest, grouped by over with separators & hollow circles)
        $recentBalls = [];
        $newestBall = null;
        try {
            if (!empty($commentaryData)) {
                $filteredCommentary = MatchStateNormalizer::filterCommentaryToCurrentInnings($commentaryData, $currentInnings, $scorecardData, $match);
                $recentBalls = MatchStateNormalizer::buildRecentBallsGrouped($filteredCommentary, 12, $currentInnings, $scorecardData, $match);
                $newestFirst = MatchStateNormalizer::extractRecentBallsFromCommentary($filteredCommentary, 1);
                $newestBall = $newestFirst[0] ?? null;
            } elseif (is_array($match['recent_balls'] ?? null) && !empty($match['recent_balls'])) {
                $filteredRecent = MatchStateNormalizer::filterCommentaryToCurrentInnings($match['recent_balls'], $currentInnings, $scorecardData, $match);
                $recentBalls = MatchStateNormalizer::buildRecentBallsGrouped($filteredRecent, 12, $currentInnings, $scorecardData, $match);
                $newestFirst = MatchStateNormalizer::extractRecentBallsFromCommentary($filteredRecent, 1);
                $newestBall = $newestFirst[0] ?? null;
            } else {
                $overHistorySource = is_array($match['over_history'] ?? $match['overHistory'] ?? $match['recent_overs'] ?? null)
                    ? ($match['over_history'] ?? $match['overHistory'] ?? $match['recent_overs'])
                    : [];
                $rawBalls = $apiService->extractRecentBalls([], $overHistorySource, 12);
                $recentBalls = array_map(static fn ($b) => is_array($b) ? array_merge($b, ['kind' => 'ball']) : ['kind' => 'ball', 'display' => (string) $b, 'type' => ''], $rawBalls);
                $newestBall = !empty($rawBalls) ? end($rawBalls) : null;
            }
        } catch (\Throwable $e) {
            $recentBalls = [];
        }
        $this->recentBalls = $recentBalls;

        // Last ball & No-ball free hit detection
        $lastBallLabel = '•';
        if ($newestBall !== null) {
            $lastBallLabel = is_array($newestBall)
                ? trim((string) ($newestBall['display'] ?? $newestBall['label'] ?? $newestBall['raw_label'] ?? $newestBall['value'] ?? $newestBall['run'] ?? $newestBall['runs'] ?? '•'))
                : trim((string) $newestBall);
            if ($lastBallLabel === '') {
                $lastBallLabel = '•';
            }
        }
        $formatUpper = strtoupper((string) ($match['format'] ?? $match['match_type'] ?? 'T20'));
        $isTestMatch = str_contains($formatUpper, 'TEST') || str_contains($formatUpper, 'FIRST-CLASS') || str_contains($formatUpper, 'FC');
        $isNoBall = !$isTestMatch && (str_contains(strtoupper($lastBallLabel), 'NB') || str_contains(strtolower((string) ($match['need_run_ball'] ?? '')), 'free hit'));

        // Live / Upcoming / Finished flags
        $hasScores = !empty($match['score_a']) || !empty($match['score_b']) || !empty($match['score']) || !empty($match['team_a_scores']) || !empty($match['team_b_scores']);
        $isLive = !$this->isCompleted && ($isEventLive || in_array($state, ['live', 'in progress', 'in_progress', 'innings break', '1', '2'], true) || ($hasScores && $result === ''));
        $isFinished = $this->isCompleted;
        $isUpcoming = !$isLive && !$isFinished;

        if ($isFinished) {
            $pollSeconds = 0;
        } elseif (in_array($this->tab, ['info', 'pointstable'], true) && empty($tossState['show_toss_banner'])) {
            $pollSeconds = 0;
        } elseif ($isLive) {
            $pollSeconds = match ($this->tab) {
                'commentary' => 15,
                default => 30,
            };
        } else {
            $pollSeconds = !empty($tossState['show_toss_banner']) ? 15 : 0;
        }

        // Team names
        $teamAName = trim((string) ($match['team_a'] ?? $match['team1'] ?? 'Team A'));
        $teamBName = trim((string) ($match['team_b'] ?? $match['team2'] ?? 'Team B'));
        $teamAShort = trim((string) ($match['team_a_short'] ?? $match['team1_short'] ?? CricketLiveApiService::generateTeamShort($teamAName)));
        $teamBShort = trim((string) ($match['team_b_short'] ?? $match['team2_short'] ?? CricketLiveApiService::generateTeamShort($teamBName)));

        // Win % & Odds (ONLY if actually available — never show 50% fallback)
        [$winPctA, $winPctB, $hasWinProb] = $this->resolveWinProbability($match, $teamAShort, $teamBShort);
        $favTeam = trim((string) ($match['fav_team'] ?? ''));
        $minRate = trim((string) ($match['min_rate'] ?? $match['rate_min'] ?? ''));
        $maxRate = trim((string) ($match['max_rate'] ?? $match['rate_max'] ?? ''));
        $hasOdds = $favTeam !== '' || ($minRate !== '' && $minRate !== '-') || ($maxRate !== '' && $maxRate !== '-');

        // Session Data (ONLY if valid)
        $rawSession = $match['session'] ?? null;
        if (is_array($rawSession) && !empty($rawSession)) {
            $sessionOver = $rawSession['over'] ?? $rawSession['s_ovr'] ?? $rawSession['session_over'] ?? null;
            $sessionMin = $rawSession['min'] ?? $rawSession['s_min'] ?? $rawSession['min_rate'] ?? $rawSession['no'] ?? null;
            $sessionMax = $rawSession['max'] ?? $rawSession['s_max'] ?? $rawSession['max_rate'] ?? $rawSession['yes'] ?? null;
        } else {
            $sessionOver = $match['s_ovr'] ?? $match['session_over'] ?? null;
            $sessionMin = $match['s_min'] ?? null;
            $sessionMax = $match['s_max'] ?? null;
        }
        $hasValidSession = !empty($sessionOver) && (int) $sessionOver > 0
            && (((float) ($sessionMin ?? 0) > 0) || ((float) ($sessionMax ?? 0) > 0));

        // 1st vs 2nd innings context (per-team overs from scorecardData)
        $homeOvers = MatchStateNormalizer::extractTeamOversFromScorecard($scorecardData, $match, 'home');
        $awayOvers = MatchStateNormalizer::extractTeamOversFromScorecard($scorecardData, $match, 'away');
        $scoreA = MatchStateNormalizer::formatScoreWithOvers(
            trim((string) ($match['score_a'] ?? $match['team_a_scores'] ?? '')),
            $match,
            'home',
            $commentaryData,
            $homeOvers,
            $scorecardData
        );
        $scoreB = MatchStateNormalizer::formatScoreWithOvers(
            trim((string) ($match['score_b'] ?? $match['team_b_scores'] ?? '')),
            $match,
            'away',
            $commentaryData,
            $awayOvers,
            $scorecardData
        );
        $isSecondInnings = count($inningsList) >= 2 || ($scoreA !== '' && $scoreB !== '');
        $runNeeded = null;
        $overPending = null;
        $predicted8 = null;
        $predicted9 = null;

        if ($isLive && $isSecondInnings) {
            $needText = (string) ($match['need_run_ball'] ?? $match['status'] ?? '');
            if (preg_match('/(\d+)\s*runs?/i', $needText, $m)) {
                $runNeeded = (int) $m[1];
            }
            if (preg_match('/(\d+(?:\.\d+)?)\s*overs?/i', $needText, $m)) {
                $overPending = $m[1];
            } elseif (preg_match('/(\d+)\s*balls?/i', $needText, $m)) {
                $b = (int) $m[1];
                $overPending = intdiv($b, 6) . '.' . ($b % 6);
            }
        }

        // Projected Score (1st innings limited overs only)
        $projectedScore = null;
        if ($isLive && !$isSecondInnings && !$isTestMatch) {
            $curRuns = 0;
            $curOversStr = '';
            if (preg_match('/(\d+)(?:\/\d+)?\s*\((\d+(?:\.\d+)?)\)/', $scoreA ?: $scoreB, $m)) {
                $curRuns = (int) $m[1];
                $curOversStr = $m[2];
            }
            $projectedScore = MatchStateNormalizer::computeProjectedScore(
                $curRuns,
                $curOversStr,
                $formatUpper,
                $isSecondInnings,
                $isFinished
            );
        }

        // Win Modal Row
        $winProb = is_array($match['win_probability'] ?? null) ? $match['win_probability'] : [];
        $winModalRow = MatchStateNormalizer::computeWinModalRow(
            isset($winProb['home_odds']) ? (float) $winProb['home_odds'] : null,
            isset($winProb['away_odds']) ? (float) $winProb['away_odds'] : null,
            $teamAShort,
            $teamBShort
        );

        // Key Stats
        $tossRaw = trim((string) ($tossState['toss_text'] ?? $matchFacts['toss'] ?? $match['toss'] ?? $match['event_toss'] ?? ''));
        $keyStats = MatchStateNormalizer::computeKeyStats(
            $match,
            $scorecardData,
            $liveBatters,
            $tossRaw,
            $projectedScore
        );

        // Partnership
        $partnershipText = $keyStats['partnership'] !== ''
            ? $keyStats['partnership']
            : trim((string) ($match['partnership'] ?? $match['current_partnership'] ?? ''));

        // Points Table (if available in match/series)
        $pointsTable = is_array($match['points_table'] ?? null) ? $match['points_table'] : [];

        // Current Matches Slider (cached 60s)
        $currentMatches = [];
        try {
            $homeData = Cache::remember('match_detail:home_dashboard_live', 60, fn () => $apiService->getHomeDashboardData());
            $liveList = is_array($homeData['live'] ?? null) ? $homeData['live'] : [];
            $currentMatches = array_values(array_slice(array_filter($liveList, function ($m) {
                return (string) ($m['match_id'] ?? $m['event_key'] ?? '') !== (string) $this->matchId;
            }), 0, 10));
        } catch (\Throwable $e) {
            Log::warning('MatchDetail: getHomeDashboardData failed', ['match_id' => $this->matchId, 'error' => $e->getMessage()]);
            $currentMatches = [];
        }

        // Latest News Slider (cached 60s)
        $latestNews = collect();
        try {
            $latestNews = Cache::remember('match_detail:latest_news', 60, function () {
                return NewsArticle::query()
                    ->where('is_published', true)
                    ->latest('published_at')
                    ->take(8)
                    ->get();
            });
        } catch (\Throwable $e) {
            Log::warning('MatchDetail: latestNews query failed', ['error' => $e->getMessage()]);
            $latestNews = collect();
        }

        // SEO
        try {
            $seoData = class_exists(CricketSeoService::class)
                ? CricketSeoService::forMatch($match, $this->tab, $commentaryData)
                : [];
        } catch (\Throwable $e) {
            $seoData = [];
        }
        if (empty($seoData['title'])) {
            $seoData['title'] = "{$teamAName} vs {$teamBName} Live Score & Scorecard | Cricwire";
        }

        $statusInfo = trim((string) ($match['event_status_info'] ?? $match['status_note'] ?? ''));
        $rrrData = ($isLive && $isSecondInnings) ? MatchStateNormalizer::computeRequiredRunRate($match, $scorecardData) : null;

        $inningsList = is_array($scorecardData['innings'] ?? null) ? $scorecardData['innings'] : [];
        $lastInning = !empty($inningsList) ? end($inningsList) : [];
        $battingTeamName = trim((string) ($lastInning['batting_team'] ?? ($isSecondInnings ? $teamBName : $teamAName)));

        $isAwayBatting = $isSecondInnings;
        if ($battingTeamName !== '') {
            if (stripos($battingTeamName, $teamBName) !== false || ($teamBShort !== '' && strcasecmp($battingTeamName, $teamBShort) === 0)) {
                $isAwayBatting = true;
            } elseif (stripos($battingTeamName, $teamAName) !== false || ($teamAShort !== '' && strcasecmp($battingTeamName, $teamAShort) === 0)) {
                $isAwayBatting = false;
            }
        }

        $rawRR = trim((string) ($isAwayBatting ? ($match['away_rr'] ?? '') : ($match['home_rr'] ?? '')));
        $currentRR = ($rawRR !== '' && $rawRR !== '0' && $rawRR !== '0.00' && (float) $rawRR > 0) ? $rawRR : null;
        $currentRRLabel = ($isAwayBatting ? $teamBShort : $teamAShort) . ' RR';

        $needText = '';
        if ($isLive && $isSecondInnings) {
            if ($statusInfo !== '' && stripos($statusInfo, 'need') !== false) {
                $needText = $statusInfo;
            } elseif ($rrrData !== null) {
                $displayTeam = $battingTeamName !== '' ? $battingTeamName : $teamBName;
                $needText = "{$displayTeam} need {$rrrData['runs_needed']} runs from {$rrrData['pending_overs']} overs.";
            }
        }

        return view('livewire.pages.match-detail', [
            'loadFailed' => false,
            'match' => $match,
            'matchFacts' => $matchFacts,
            'scorecardData' => $scorecardData,
            'commentaryData' => $commentaryData,
            'commentaryLimit' => $this->commentaryLimit,
            'pointsTable' => $pointsTable,
            'liveBatters' => array_values(array_slice($liveBatters, 0, 2)),
            'liveBowlers' => array_values(array_slice($liveBowlers, 0, 2)),
            'partnershipText' => $partnershipText,
            'recentBalls' => $recentBalls,
            'lastBallLabel' => $lastBallLabel,
            'isNoBall' => $isNoBall,
            'tossState' => $tossState,
            'isLive' => $isLive,
            'isFinished' => $isFinished,
            'currentMatches' => $currentMatches,
            'latestNews' => $latestNews,
            'isUpcoming' => $isUpcoming,
            'isSecondInnings' => $isSecondInnings,
            'needText' => $needText,
            'statusInfo' => $statusInfo,
            'currentRR' => $currentRR,
            'currentRRLabel' => $currentRRLabel,
            'rrrData' => $rrrData,
            'runNeeded' => $runNeeded,
            'overPending' => $overPending,
            'predicted8' => $predicted8,
            'predicted9' => $predicted9,
            'projectedScore' => $projectedScore,
            'winModalRow' => $winModalRow,
            'keyStats' => $keyStats,
            'pollSeconds' => $pollSeconds,
            'teamAName' => $teamAName,
            'teamBName' => $teamBName,
            'teamAShort' => $teamAShort,
            'teamBShort' => $teamBShort,
            'scoreA' => $scoreA,
            'scoreB' => $scoreB,
            'winPctA' => $winPctA,
            'winPctB' => $winPctB,
            'hasWinProb' => $hasWinProb,
            'favTeam' => $favTeam,
            'minRate' => $minRate !== '' ? $minRate : '-',
            'maxRate' => $maxRate !== '' ? $maxRate : '-',
            'hasOdds' => $hasOdds,
            'hasValidSession' => $hasValidSession,
            'sessionOver' => $sessionOver,
            'sessionMin' => $sessionMin ?? '-',
            'sessionMax' => $sessionMax ?? '-',
            'seoData' => $seoData,
        ])->layout('components.layouts.app', [
            'seoData' => $seoData,
            'title' => $seoData['title'],
        ]);
    }

    protected function loadPayload(CricketLiveApiService $apiService): array
    {
        try {
            if (config('services.cricketapi.provider') === 'api-cricket.com') {
                $payload = app(ApiCricketService::class)->getMatchDetail($this->matchId);
            } else {
                $payload = $apiService->getFastMatchData($this->matchId, true);
            }
            return is_array($payload) ? $payload : [];
        } catch (\Throwable $e) {
            Log::warning('MatchDetail: loadPayload failed', ['match_id' => $this->matchId, 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Resolve Win % ONLY when explicit probability or market rate is available.
     *
     * @return array{0: int|null, 1: int|null, 2: bool}
     */
    protected function resolveWinProbability(array $match, string $teamAShort, string $teamBShort): array
    {
        $probA = $match['team_a_win_pct'] ?? $match['win_pct_a'] ?? $match['win_probability']['team_a'] ?? null;
        $probB = $match['team_b_win_pct'] ?? $match['win_pct_b'] ?? $match['win_probability']['team_b'] ?? null;

        if (is_numeric($probA) && is_numeric($probB) && ((int) $probA + (int) $probB) > 0) {
            $a = max(1, min(99, (int) round((float) $probA)));
            return [$a, 100 - $a, true];
        }

        $fav = strtolower(trim((string) ($match['fav_team'] ?? '')));
        $minRate = (float) ($match['min_rate'] ?? $match['rate_min'] ?? 0);
        if ($minRate > 0) {
            // Rate format: >10 is paise/Indian odds (e.g. 50 -> 1.50), <1 is fractional offset (0.50 -> 1.50), else decimal.
            $decimal = $minRate > 10 ? (1 + ($minRate / 100)) : ($minRate < 1 ? 1 + $minRate : $minRate);
            $implied = (int) max(5, min(95, round(100 / max(1.01, $decimal))));
            if ($fav !== '') {
                $teamBFull = strtolower(trim((string) ($match['team_b'] ?? $match['team2'] ?? '')));
                $teamBLower = strtolower(trim($teamBShort));
                $isTeamBFav = ($teamBLower !== '' && ($fav === $teamBLower || preg_match('/\b' . preg_quote($teamBLower, '/') . '\b/', $fav)))
                    || ($teamBFull !== '' && ($fav === $teamBFull || preg_match('/\b' . preg_quote($teamBFull, '/') . '\b/', $fav)));
                if ($isTeamBFav) {
                    return [100 - $implied, $implied, true];
                }
            }
            return [$implied, 100 - $implied, true];
        }

        return [null, null, false];
    }
}
