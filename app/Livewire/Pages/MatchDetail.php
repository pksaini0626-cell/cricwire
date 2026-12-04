<?php

namespace App\Livewire\Pages;

use App\Helpers\CricketMatchFormatter;
use App\Helpers\CricketSlugHelper;
use App\Http\Controllers\Cricket\CompletedMatchController;
use App\Models\ManagedMatch;
use App\Services\Cricket\ApiCricketService;
use App\Services\Cricket\CricketLiveApiService;
use App\Services\Cricket\CricketUrlService;
use App\Services\Seo\CricketSeoService;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

class MatchDetail extends Component
{
    public string|int $matchId;
    public string $tab = 'scorecard';
    public ?string $seriesSlug = null;
    public ?string $matchSlug = null;
    public bool $isCompleted = false;
    public array $recentBalls = [];

    /**
     * Mount component supporting both:
     * 1. SEO route: /match-detail/{seriesSlug}/{tab}/{matchSlug}
     * 2. Legacy route: /live-cricket-score/{matchId}/{tab?}
     */
    public function mount(
        string|int|null $matchId = null,
        ?string $tab = 'live-line',
        ?string $seriesSlug = null,
        ?string $matchSlug = null
    ): void {
        $this->seriesSlug = $seriesSlug;
        $this->matchSlug = $matchSlug;

        $resolved = !empty($matchSlug) ? CricketSlugHelper::extractMatchId($matchSlug) : null;
        if (!$resolved) {
            $resolved = CricketUrlService::resolveMatchId($matchSlug ?: $matchId);
        }

        $this->matchId = $resolved ?? $matchId ?? 1;

        $requestedTab = CricketUrlService::normalizeTab($tab);
        if (!in_array($requestedTab, ['commentary', 'info', 'scorecard'], true)) {
            $requestedTab = 'scorecard';
        }
        $this->tab = $requestedTab;

        $isCrawler = request()->attributes->get('is_search_crawler') || app()->bound('crawler_read_only_mode');
        if (!$isCrawler) {
            Cache::put("watching:match:{$this->matchId}", now()->timestamp, 45);
            Cache::put('active_site_visitor', now()->timestamp, 120);
        }
    }

    public function setTab(string $tab): void
    {
        $cleanTab = CricketUrlService::normalizeTab($tab);
        if (!in_array($cleanTab, ['commentary', 'info', 'scorecard'], true)) {
            $cleanTab = 'scorecard';
        }
        $this->tab = $cleanTab;

        if ($this->seriesSlug && $this->matchSlug) {
            $url = route('match.detail', [
                'seriesSlug' => $this->seriesSlug,
                'tab' => $cleanTab,
                'matchSlug' => $this->matchSlug,
            ]);
            $this->js("window.history.replaceState({}, '', '{$url}')");
        }
    }

    public function render(CricketLiveApiService $apiService)
    {
        $managed = ManagedMatch::where('match_id', $this->matchId)->first();
        if ($managed && !$managed->is_covered) {
            abort(404, 'Match not found or coverage skipped.');
        }

        $payload = $this->loadPayload($apiService);
        $match = $payload;

        // Status detection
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

        $completion = CricketLiveApiService::detectMatchCompletion($match, $match['scorecard'] ?? []);
        $this->isCompleted = $isCompletedStatus
            || $isCompletedResult
            || !empty($completion['is_completed'])
            || CompletedMatchController::isFinishedMatch($match)
            || $apiService->isFinishedMatch($this->matchId);

        // Merge archived finished match data if completed
        $scorecardData = is_array($match['scorecard'] ?? null) ? $match['scorecard'] : [];
        $commentaryData = is_array($match['commentary'] ?? null) ? $match['commentary'] : [];
        $matchFacts = is_array($match['facts'] ?? null) ? $match['facts'] : [];

        if ($this->isCompleted) {
            $match['is_live'] = false;
            $match['match_status'] = 'Finished';
            try {
                $finishedPayload = app(\App\Http\Controllers\Cricket\FinishedMatchController::class)->getOrArchive($this->matchId, $match);
                if (is_array($finishedPayload) && !empty($finishedPayload)) {
                    $match = array_merge($match, $finishedPayload);
                    if (!empty($finishedPayload['scorecard']) && is_array($finishedPayload['scorecard'])) {
                        $scorecardData = $finishedPayload['scorecard'];
                    }
                    if (!empty($finishedPayload['facts']) && is_array($finishedPayload['facts'])) {
                        $matchFacts = array_merge($matchFacts, $finishedPayload['facts']);
                    }
                }
            } catch (\Throwable $e) {
                // Keep existing payload
            }
        } else {
            if (empty($scorecardData)) {
                try {
                    $scRes = $apiService->getScorecard($this->matchId);
                    $scorecardData = is_array($scRes['innings'] ?? null) ? $scRes['innings'] : (is_array($scRes) ? $scRes : []);
                } catch (\Throwable $e) {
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
                    $commentaryData = [];
                }
            }
        }

        if (empty($matchFacts)) {
            try {
                $fetchedFacts = $apiService->getMatchFacts($this->matchId, $match);
                if (is_array($fetchedFacts) && !empty($fetchedFacts)) {
                    $matchFacts = $fetchedFacts;
                }
            } catch (\Throwable $e) {
                // Keep empty
            }
        }

        $tossState = $apiService->resolveTossDisplayState($match, $matchFacts);

        // Extract live batters & bowlers safely
        $liveBatters = is_array($match['batters'] ?? $match['live_batters'] ?? $match['batsman'] ?? null)
            ? ($match['batters'] ?? $match['live_batters'] ?? $match['batsman'])
            : [];

        $rawBowlers = $match['bowler'] ?? $match['live_bowlers'] ?? $match['live_bowler'] ?? [];
        $liveBowlers = [];
        if (is_array($rawBowlers)) {
            if (isset($rawBowlers['name'])) {
                $rawBowlers = [$rawBowlers];
            }
            foreach ($rawBowlers as $idx => $b) {
                if (is_array($b) && !empty($b['name']) && $b['name'] !== '-') {
                    $liveBowlers[] = [
                        'name' => trim((string) $b['name']),
                        'overs' => CricketMatchFormatter::normalizeOvers($b['overs'] ?? $b['over'] ?? '0.0'),
                        'maidens' => (int) ($b['maidens'] ?? $b['maiden'] ?? 0),
                        'runs' => (int) ($b['runs'] ?? $b['run'] ?? 0),
                        'wickets' => (int) ($b['wickets'] ?? $b['wicket'] ?? 0),
                        'economy' => (string) ($b['economy'] ?? '0.00'),
                        'is_current' => $idx === 0,
                    ];
                }
            }
        }

        // Extract recent balls
        $recentBalls = [];
        try {
            $recentSource = !empty($commentaryData)
                ? $commentaryData
                : (is_array($match['recent_balls'] ?? null) ? $match['recent_balls'] : []);
            $overHistorySource = is_array($match['over_history'] ?? $match['overHistory'] ?? $match['recent_overs'] ?? null)
                ? ($match['over_history'] ?? $match['overHistory'] ?? $match['recent_overs'])
                : [];
            $recentBalls = $apiService->extractRecentBalls($recentSource, $overHistorySource, 18);
        } catch (\Throwable $e) {
            $recentBalls = [];
        }
        $this->recentBalls = $recentBalls;

        // Live / Upcoming / Finished flags
        $hasScores = !empty($match['score_a']) || !empty($match['score_b']) || !empty($match['score']) || !empty($match['team_a_scores']) || !empty($match['team_b_scores']);
        $isLive = !$this->isCompleted && (in_array($state, ['live', 'in progress', 'in_progress', 'innings break', '1', '2'], true) || ($hasScores && $result === ''));
        $isFinished = $this->isCompleted;
        $isUpcoming = !$isLive && !$isFinished;

        $format = strtoupper((string) ($match['format'] ?? $match['match_type'] ?? 'T20'));
        $pollSeconds = $isLive ? match ($format) {
            'T20' => \App\Support\LiveEngineConfig::pollIntervalT20(),
            'TEST' => \App\Support\LiveEngineConfig::pollIntervalTest(),
            default => \App\Support\LiveEngineConfig::pollIntervalOdi(),
        } : ($tossState['show_toss_banner'] ? 15 : 0);

        // Team names & flags
        $teamAName = trim((string) ($match['team_a'] ?? $match['team1'] ?? 'Team A'));
        $teamBName = trim((string) ($match['team_b'] ?? $match['team2'] ?? 'Team B'));
        $teamAShort = trim((string) ($match['team_a_short'] ?? $match['team1_short'] ?? CricketLiveApiService::generateTeamShort($teamAName)));
        $teamBShort = trim((string) ($match['team_b_short'] ?? $match['team2_short'] ?? CricketLiveApiService::generateTeamShort($teamBName)));

        // Win % calculation (explicit probability -> implied from odds -> 50/50 fallback)
        [$winPctA, $winPctB] = $this->resolveWinProbability($match, $teamAShort, $teamBShort);

        // Match Odds
        $favTeam = trim((string) ($match['fav_team'] ?? ''));
        $minRate = trim((string) ($match['min_rate'] ?? $match['rate_min'] ?? ''));
        $maxRate = trim((string) ($match['max_rate'] ?? $match['rate_max'] ?? ''));
        $hasOdds = $favTeam !== '' || ($minRate !== '' && $minRate !== '-') || ($maxRate !== '' && $maxRate !== '-');

        // Session Data (show ONLY if valid session exists)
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

        // SEO
        try {
            $seoData = class_exists(CricketSeoService::class)
                ? CricketSeoService::forMatch($match, $this->tab, $commentaryData)
                : [];
        } catch (\Throwable $e) {
            $seoData = [];
        }
        if (empty($seoData['title'])) {
            $seoData['title'] = "{$teamAName} vs {$teamBName} Live Score, Odds & Scorecard | Cricwire";
        }

        return view('livewire.pages.match-detail', [
            'match' => $match,
            'matchFacts' => $matchFacts,
            'scorecardData' => $scorecardData,
            'commentaryData' => $commentaryData,
            'liveBatters' => array_values(array_slice($liveBatters, 0, 2)),
            'liveBowlers' => array_values(array_slice($liveBowlers, 0, 2)),
            'recentBalls' => $recentBalls,
            'tossState' => $tossState,
            'isLive' => $isLive,
            'isFinished' => $isFinished,
            'isUpcoming' => $isUpcoming,
            'pollSeconds' => $pollSeconds,
            'teamAName' => $teamAName,
            'teamBName' => $teamBName,
            'teamAShort' => $teamAShort,
            'teamBShort' => $teamBShort,
            'winPctA' => $winPctA,
            'winPctB' => $winPctB,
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
            return [];
        }
    }

    /**
     * Resolve Win % from explicit API fields or implied market rate, falling back to 50/50.
     *
     * @return array{0: int, 1: int}
     */
    protected function resolveWinProbability(array $match, string $teamAShort, string $teamBShort): array
    {
        $probA = $match['team_a_win_pct'] ?? $match['win_pct_a'] ?? $match['win_probability']['team_a'] ?? null;
        $probB = $match['team_b_win_pct'] ?? $match['win_pct_b'] ?? $match['win_probability']['team_b'] ?? null;

        if (is_numeric($probA) && is_numeric($probB) && ((int) $probA + (int) $probB) > 0) {
            $a = max(1, min(99, (int) round((float) $probA)));
            return [$a, 100 - $a];
        }

        $fav = strtolower(trim((string) ($match['fav_team'] ?? '')));
        $minRate = (float) ($match['min_rate'] ?? $match['rate_min'] ?? 0);
        if ($minRate > 0) {
            // Handle bhav (e.g. 45 => 1.45 decimal) or decimal odds (e.g. 1.45)
            $decimal = $minRate > 10 ? (1 + ($minRate / 100)) : ($minRate < 1 ? 1 + $minRate : $minRate);
            $implied = (int) max(5, min(95, round(100 / max(1.01, $decimal))));
            if ($fav !== '' && str_contains($fav, strtolower($teamBShort))) {
                return [100 - $implied, $implied];
            }
            return [$implied, 100 - $implied];
        }

        return [50, 50];
    }
}
