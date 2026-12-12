<?php

namespace App\Livewire\Pages;

use App\Helpers\CricketMatchFormatter;
use App\Helpers\CricketSlugHelper;
use App\Http\Controllers\Cricket\CompletedMatchController;
use App\Models\CompletedMatchScorecard;
use App\Models\FinishedMatch;
use App\Models\ManagedMatch;
use App\Models\SquadBattle;
use App\Services\Cricket\CricketLiveApiService;
use App\Services\Cricket\MatchStateNormalizer;
use App\Services\CricGemsService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

class HomeLiveScores extends Component
{
    public string $activeTab = 'live';
    public int $upcomingPage = 1;
    public int $finishedPage = 1;
    public int $perPage = 10;

    public function mount(CricGemsService $cricGemsService): void
    {
        if (Auth::check()) {
            $cricGemsService->syncOnAuthenticatedVisit(Auth::user());
        }
    }

    public function setTab(string $tab): void
    {
        $clean = strtolower($tab);
        if ($clean === 'recent') {
            $clean = 'finished';
        }
        $allowed = ['live', 'upcoming', 'finished'];
        if (in_array($clean, $allowed, true)) {
            $this->activeTab = $clean;
        }
    }

    public function nextUpcomingPage(): void
    {
        $this->upcomingPage++;
    }

    public function prevUpcomingPage(): void
    {
        if ($this->upcomingPage > 1) {
            $this->upcomingPage--;
        }
    }

    public function setUpcomingPage(int $page): void
    {
        $this->upcomingPage = max(1, $page);
    }

    public function nextFinishedPage(): void
    {
        $this->finishedPage++;
    }

    public function prevFinishedPage(): void
    {
        if ($this->finishedPage > 1) {
            $this->finishedPage--;
        }
    }

    public function setFinishedPage(int $page): void
    {
        $this->finishedPage = max(1, $page);
    }

    public function render(
        \App\Http\Controllers\Cricket\LiveMatchController $liveController,
        \App\Http\Controllers\Cricket\UpcomingMatchController $upcomingController,
        \App\Http\Controllers\Cricket\FinishedMatchController $finishedController,
        CricketLiveApiService $apiService
    ) {
        // Track active visitor (skip for search crawlers)
        if (!request()->attributes->get('is_search_crawler') && !app()->bound('crawler_read_only_mode')) {
            \Illuminate\Support\Facades\Cache::put('active_site_visitor', now()->timestamp, 120);
        }

        $formatList = fn (array $items) => array_values(array_map(
            fn ($m) => CricketMatchFormatter::formatMatchForCard($m),
            $items
        ));

        $provider = (string) config('services.cricketapi.provider');
        $matchBundle = Cache::remember("home:matches_bundle:v1:{$provider}", 8, function () use (
            $provider,
            $formatList,
            $liveController,
            $upcomingController,
            $finishedController,
            $apiService
        ) {
            if ($provider === 'api-cricket.com') {
                $apiCricket = app(\App\Services\Cricket\ApiCricketService::class);
                $liveMatches = $formatList($apiCricket->getLiveScores());
                $events = $apiCricket->getEvents(
                    now('Asia/Kolkata')->subDay()->format('Y-m-d'),
                    now('Asia/Kolkata')->addDay()->format('Y-m-d')
                );
                $upcomingMatches = $formatList($events['upcoming'] ?? []);
                $todayUpcomingMatches = $formatList($apiService->filterTodayUpcomingMatches($upcomingMatches));
                $finishedMatches = $formatList($events['recent'] ?? []);

                // Time sort, no pinning
                usort($liveMatches, fn ($a, $b) => ($a['start_time_ist'] ?? 0) <=> ($b['start_time_ist'] ?? 0));
                usort($upcomingMatches, fn ($a, $b) => ($a['start_time_ist'] ?? 0) <=> ($b['start_time_ist'] ?? 0));
                usort($finishedMatches, fn ($a, $b) => ($b['start_time_ist'] ?? 0) <=> ($a['start_time_ist'] ?? 0));
            } else {
                $liveMatches = $apiService->enrichMatchesWithTossState($formatList($liveController->getLiveMatches()), false);
                $upcomingMatches = $formatList($upcomingController->getUpcomingMatches());
                $todayUpcomingMatches = $apiService->enrichMatchesWithTossState($formatList($apiService->filterTodayUpcomingMatches($upcomingMatches)), false);
                $finishedMatches = $formatList($finishedController->getFinishedMatches());
            }

            // Never show Not Covered (is_covered = false) or skipped-series matches anywhere on the homescreen
            return [
                'liveMatches' => $apiService->filterAllowedMatches($liveMatches),
                'upcomingMatches' => $apiService->filterAllowedMatches($upcomingMatches),
                'todayUpcomingMatches' => $apiService->filterAllowedMatches($todayUpcomingMatches),
                'finishedMatches' => $apiService->filterAllowedMatches($finishedMatches),
            ];
        });

        $liveMatches = $matchBundle['liveMatches'];
        $upcomingMatches = $matchBundle['upcomingMatches'];
        $todayUpcomingMatches = $matchBundle['todayUpcomingMatches'];
        $finishedMatches = $matchBundle['finishedMatches'];

        // Pagination bounds calculation
        $upcomingTotal = count($upcomingMatches);
        $upcomingTotalPages = max(1, (int) ceil($upcomingTotal / $this->perPage));
        if ($this->upcomingPage > $upcomingTotalPages) {
            $this->upcomingPage = $upcomingTotalPages;
        }

        $finishedTotal = count($finishedMatches);
        $finishedTotalPages = max(1, (int) ceil($finishedTotal / $this->perPage));
        if ($this->finishedPage > $finishedTotalPages) {
            $this->finishedPage = $finishedTotalPages;
        }

        // Paginated slices for upcoming and finished
        $paginatedUpcomingMatches = array_slice($upcomingMatches, ($this->upcomingPage - 1) * $this->perPage, $this->perPage);
        if ($this->activeTab === 'upcoming' && !empty($paginatedUpcomingMatches)) {
            $paginatedUpcomingMatches = $apiService->enrichMatchesWithTossState($paginatedUpcomingMatches, false);
        }
        $paginatedFinishedMatches = array_slice($finishedMatches, ($this->finishedPage - 1) * $this->perPage, $this->perPage);

        // Hydrate missing finished scores for the active finished page (DB archive + once-per-match scorecard lookup)
        if ($this->activeTab === 'finished' && !empty($paginatedFinishedMatches)) {
            $paginatedFinishedMatches = $formatList($finishedController->hydratePageMatches($paginatedFinishedMatches));
            $hydratedById = [];
            foreach ($paginatedFinishedMatches as $hm) {
                $hId = (string) ($hm['match_id'] ?? $hm['id'] ?? '');
                if ($hId !== '') {
                    $hydratedById[$hId] = $hm;
                }
            }
            $finishedMatches = array_map(function ($m) use ($hydratedById) {
                $mId = (string) ($m['match_id'] ?? $m['id'] ?? '');
                return $hydratedById[$mId] ?? $m;
            }, $finishedMatches);
        }

        // Selected list based on active tab
        $currentMatches = match ($this->activeTab) {
            'upcoming' => $paginatedUpcomingMatches,
            'finished' => $paginatedFinishedMatches,
            default => $liveMatches,
        };

        $featuredNews = Cache::remember('home:featured_news:v1', 300, function () {
            $featured = \App\Models\NewsArticle::where('status', 'published')
                ->where('is_featured', true)
                ->latest('published_at')
                ->take(2)
                ->get();

            if ($featured->isEmpty()) {
                $featured = \App\Models\NewsArticle::where('status', 'published')
                    ->latest('published_at')
                    ->take(1)
                    ->get();
            }

            return $featured;
        });

        $recentNews = Cache::remember('home:recent_news:v1', 300, function () {
            return \App\Models\NewsArticle::where('status', 'published')
                ->latest('published_at')
                ->take(5)
                ->get();
        });

        $activePoll = Cache::remember('home:active_poll:v1', 120, function () {
            return \App\Models\Poll::where('is_active', true)
                ->where('question', 'not like', '%Team A and Team B%')
                ->where('option_a', '!=', 'Team A')
                ->where('option_b', '!=', 'Team B')
                ->where('question', 'not like', '%TBD%')
                ->where('question', 'not like', '%TBA%')
                ->latest()
                ->first();
        });

        $seoData = class_exists(\App\Services\Seo\CricketSeoService::class)
            ? \App\Services\Seo\CricketSeoService::forHome()
            : [
                'title' => 'Live Cricket Scores & Ball-by-Ball Commentary | CricWire',
                'description' => 'Fastest live cricket score updates, ball-by-ball commentary, and match schedules.',
            ];

        // Pending / Live Draft / Pre-Lock Playing XI Captain Battles for Top Sliding Bar (logged-in users)
        $captainAlertBattles = collect();
        if (Auth::check()) {
            $uid = Auth::id();
            $captainAlertBattles = SquadBattle::with(['challenger', 'opponent'])
                ->where(function ($q) use ($uid) {
                    $q->where(function ($sub) use ($uid) {
                        $sub->where('opponent_id', $uid)
                            ->where('status', SquadBattle::STATUS_PENDING_ACCEPT);
                    })->orWhere(function ($sub) use ($uid) {
                        $sub->where(function ($p) use ($uid) {
                            $p->where('challenger_id', $uid)->orWhere('opponent_id', $uid);
                        })->where('status', SquadBattle::STATUS_DRAFTING);
                    })->orWhere(function ($sub) use ($uid) {
                        $sub->where(function ($p) use ($uid) {
                            $p->where('challenger_id', $uid)->orWhere('opponent_id', $uid);
                        })->where('status', SquadBattle::STATUS_LOCKED_LIVE)
                          ->whereNotNull('playing_xi_notified_at');
                    });
                })
                ->where(function ($q) {
                    $q->whereNull('locks_at')->orWhere('locks_at', '>', now());
                })
                ->latest('id')
                ->take(5)
                ->get();
        }

        // Bottom Homepage Slider: Live, Upcoming Draft, & Recent Settled Captain Battles
        $recentSquadBattles = SquadBattle::with(['challenger', 'opponent', 'winner'])
            ->whereIn('status', [
                SquadBattle::STATUS_DRAFTING,
                SquadBattle::STATUS_LOCKED_LIVE,
                SquadBattle::STATUS_SETTLED,
            ])
            ->latest('id')
            ->take(10)
            ->get();

        $recentResultStories = $this->buildLast24HoursResultStories($finishedMatches);

        return view('livewire.pages.home-live-scores', [
            'activeTab' => $this->activeTab,
            'liveCount' => count($liveMatches),
            'upcomingCount' => $upcomingTotal,
            'finishedCount' => $finishedTotal,
            'liveMatches' => $liveMatches,
            'upcomingMatches' => $upcomingMatches,
            'todayUpcomingMatches' => $todayUpcomingMatches,
            'finishedMatches' => $finishedMatches,
            'paginatedUpcomingMatches' => $paginatedUpcomingMatches,
            'paginatedFinishedMatches' => $paginatedFinishedMatches,
            'upcomingPage' => $this->upcomingPage,
            'upcomingTotalPages' => $upcomingTotalPages,
            'finishedPage' => $this->finishedPage,
            'finishedTotalPages' => $finishedTotalPages,
            'perPage' => $this->perPage,
            'matches' => $currentMatches,
            'featuredNews' => $featuredNews,
            'recentNews' => $recentNews,
            'activePoll' => $activePoll,
            'seoData' => $seoData,
            'captainAlertBattles' => $captainAlertBattles,
            'recentSquadBattles' => $recentSquadBattles,
            'recentResultStories' => $recentResultStories,
        ])->layout('layouts.app', [
            'seoData' => $seoData,
            'title' => $seoData['title'] ?? 'CricWire - Live Cricket Scores',
        ]);
    }

    /**
     * Build Instagram-style circular result stories strictly for genuinely completed matches
     * finished or played within the last 24 hours (Asia/Kolkata), using zero extra API calls.
     */
    public function buildLast24HoursResultStories(array $recentMatches): array
    {
        $nowIst = Carbon::now('Asia/Kolkata');
        $cutoffIst = $nowIst->copy()->subHours(24);
        $cutoffDb = $cutoffIst->copy()->setTimezone(config('app.timezone', 'UTC'));

        $candidatesById = [];
        $ingestCandidate = static function (array $item) use (&$candidatesById): void {
            $id = (string) ($item['match_id'] ?? $item['id'] ?? $item['raw']['match_id'] ?? '');
            if ($id === '') {
                return;
            }
            if (!isset($item['series_id']) && !empty($item['raw']['series_id'])) {
                $item['series_id'] = $item['raw']['series_id'];
            }
            $candidatesById[$id] = isset($candidatesById[$id])
                ? array_merge($item, $candidatesById[$id])
                : $item;
        };

        foreach ($recentMatches as $match) {
            if (is_array($match)) {
                $ingestCandidate($match);
            }
        }

        // Supplement from static public/live-data/home.json without any upstream API calls
        $staticHomeFile = public_path('live-data/home.json');
        if (is_file($staticHomeFile)) {
            $decoded = json_decode((string) @file_get_contents($staticHomeFile), true);
            if (is_array($decoded)) {
                foreach (['recent', 'finished'] as $bucket) {
                    if (!empty($decoded[$bucket]) && is_array($decoded[$bucket])) {
                        foreach ($decoded[$bucket] as $match) {
                            if (is_array($match)) {
                                $ingestCandidate($match);
                            }
                        }
                    }
                }
            }
        }

        // Query DB archives created/updated in the last 24 hours
        $recentArchivedRows = FinishedMatch::query()
            ->where(function ($q) use ($cutoffDb) {
                $q->where('updated_at', '>=', $cutoffDb)
                    ->orWhere('fetched_at', '>=', $cutoffDb)
                    ->orWhere('archived_at', '>=', $cutoffDb);
            })
            ->orderByDesc('archived_at')
            ->orderByDesc('updated_at')
            ->limit(30)
            ->get();

        foreach ($recentArchivedRows as $row) {
            $payload = is_array($row->match_data) && !empty($row->match_data)
                ? $row->match_data
                : (is_array($row->match_json) ? $row->match_json : []);
            $payload['match_id'] = (string) ($payload['match_id'] ?? $row->match_id);
            $payload['series_name'] = $payload['series_name'] ?? $payload['series'] ?? $row->series_name;
            $payload['match_desc'] = $payload['match_desc'] ?? $payload['matchs'] ?? $row->match_title;
            $payload['result'] = $payload['result'] ?? $row->result_text;
            $ingestCandidate($payload);
        }

        $recentScorecardRows = CompletedMatchScorecard::query()
            ->where(function ($q) use ($cutoffDb) {
                $q->where('updated_at', '>=', $cutoffDb)
                    ->orWhere('created_at', '>=', $cutoffDb);
            })
            ->orderByDesc('updated_at')
            ->limit(30)
            ->get();

        foreach ($recentScorecardRows as $row) {
            $scPayload = is_array($row->scorecard_payload) ? $row->scorecard_payload : [];
            $scFacts = is_array($scPayload['match_facts'] ?? null) ? $scPayload['match_facts'] : [];
            $ingestCandidate([
                'match_id' => (string) $row->match_id,
                'series_name' => $row->series_name ?: ($scFacts['series'] ?? ''),
                'match_desc' => $row->match_title ?: 'Match',
                'result' => $row->result_text ?: ($scPayload['result'] ?? ''),
                'toss' => $scPayload['toss'] ?? ($scFacts['toss'] ?? ''),
                'facts' => $scFacts,
                'scorecard' => $scPayload['innings'] ?? $scPayload,
                'state' => 'Finished',
                'match_status' => 'Finished',
                'is_completed' => true,
            ]);
        }

        if (empty($candidatesById)) {
            return [];
        }

        // Batch-load DB archives & ManagedMatch coverage for all candidate IDs (0 API calls)
        $allIds = array_keys($candidatesById);
        $finishedById = FinishedMatch::whereIn('match_id', $allIds)->get()->keyBy('match_id');
        $scorecardsById = CompletedMatchScorecard::whereIn('match_id', $allIds)->get()->keyBy('match_id');
        $managedById = ManagedMatch::whereIn('match_id', array_map('intval', $allIds))
            ->get()
            ->keyBy(fn ($m) => (string) $m->match_id);

        // Merge archive payloads onto candidates before filtering skipped series/uncovered matches
        $mergedList = [];
        foreach ($candidatesById as $matchId => $match) {
            $fmRow = $finishedById->get($matchId);
            $cmsRow = $scorecardsById->get($matchId);
            $managedRow = $managedById->get($matchId);

            if ($managedRow && $managedRow->is_covered === false) {
                continue;
            }
            if (isset($match['is_covered']) && $match['is_covered'] === false) {
                continue;
            }

            $mergedList[] = $this->mergeStoryArchiveData($match, $fmRow, $cmsRow, $managedRow);
        }

        // Filter out skipped series via SkippedSeries + ManagedMatch
        $allowedMatches = app(CricketLiveApiService::class)->filterAllowedMatches($mergedList);

        $stories = [];
        $seenIds = [];

        foreach ($allowedMatches as $match) {
            $matchId = (string) ($match['match_id'] ?? $match['id'] ?? '');
            if ($matchId === '' || isset($seenIds[$matchId])) {
                continue;
            }

            if (!$this->isGenuinelyFinishedStoryMatch($match)) {
                continue;
            }

            $fmRow = $finishedById->get($matchId);
            $cmsRow = $scorecardsById->get($matchId);
            $managedRow = $managedById->get($matchId);

            $completedAtIst = $this->resolveStoryCompletionTimeIst($match, $fmRow, $cmsRow, $managedRow, $nowIst);
            if ($completedAtIst === null) {
                continue;
            }
            if ($completedAtIst->lt($cutoffIst) || $completedAtIst->gt($nowIst->copy()->addMinutes(5))) {
                continue;
            }

            $displayAtIst = $completedAtIst->gt($nowIst) ? $nowIst->copy() : $completedAtIst;
            $formatted = CricketMatchFormatter::formatMatchForCard($match);
            $scorecard = is_array($match['scorecard'] ?? null) ? $match['scorecard'] : [];
            $normalizedScores = MatchStateNormalizer::normalizeScores($formatted, $scorecard, 'finished');

            $scoreA = $this->formatStoryScore($formatted, $normalizedScores['score_a'] ?? '', 'a');
            $scoreB = $this->formatStoryScore($formatted, $normalizedScores['score_b'] ?? '', 'b');

            $resultText = $this->extractStoryResultText($match, $formatted);
            if ($resultText === '') {
                continue;
            }

            $seenIds[$matchId] = true;

            $teamA = trim((string) ($formatted['team_a'] ?? 'Team A'));
            $teamB = trim((string) ($formatted['team_b'] ?? 'Team B'));
            $placeholderNames = ['team a', 'team b', 'tbd', 'tba', ''];
            if (in_array(strtolower($teamA), $placeholderNames, true) && in_array(strtolower($teamB), $placeholderNames, true)) {
                continue;
            }
            $teamAShort = trim((string) ($formatted['team_a_short'] ?? CricketLiveApiService::generateTeamShort($teamA)));
            $teamBShort = trim((string) ($formatted['team_b_short'] ?? CricketLiveApiService::generateTeamShort($teamB)));

            $stories[] = [
                'match_id' => $matchId,
                'series_name' => trim((string) ($formatted['series_name'] ?? $formatted['series'] ?? 'Cricket Series')),
                'match_desc' => trim((string) ($formatted['match_desc'] ?? $formatted['matchs'] ?? $formatted['format'] ?? 'Match')),
                'team_a' => $teamA,
                'team_a_short' => $teamAShort,
                'team_a_flag' => $this->sanitizeFlagUrl($formatted['team_a_img'] ?? $match['team_a_flag'] ?? null),
                'team_b' => $teamB,
                'team_b_short' => $teamBShort,
                'team_b_flag' => $this->sanitizeFlagUrl($formatted['team_b_img'] ?? $match['team_b_flag'] ?? null),
                'score_a' => $scoreA,
                'score_b' => $scoreB,
                'winner_name' => $this->extractStoryWinnerName($match, $resultText, $teamA, $teamAShort, $teamB, $teamBShort),
                'result_text' => $resultText,
                'toss_text' => $this->extractStoryTossText($match, $cmsRow, $managedRow),
                'man_of_the_match' => $this->extractManOfTheMatch($match, $cmsRow),
                'detail_url' => CricketSlugHelper::getMatchUrl($formatted, 'scorecard'),
                'completed_ago' => $this->formatCompletedAgo($displayAtIst, $nowIst),
                '_sort_ts' => $displayAtIst->timestamp,
            ];
        }

        usort($stories, static fn (array $a, array $b) => ($b['_sort_ts'] ?? 0) <=> ($a['_sort_ts'] ?? 0));

        return array_values(array_map(static function (array $story): array {
            unset($story['_sort_ts']);
            return $story;
        }, array_slice($stories, 0, 15)));
    }

    /**
     * Merge archived FinishedMatch, CompletedMatchScorecard, and ManagedMatch fields into a candidate match.
     */
    private function mergeStoryArchiveData(
        array $match,
        ?FinishedMatch $fmRow,
        ?CompletedMatchScorecard $cmsRow,
        ?ManagedMatch $managedRow
    ): array {
        if ($fmRow) {
            $stored = is_array($fmRow->match_data) && !empty($fmRow->match_data)
                ? $fmRow->match_data
                : (is_array($fmRow->match_json) ? $fmRow->match_json : []);

            foreach ($stored as $k => $v) {
                if ((!isset($match[$k]) || $match[$k] === '' || $match[$k] === null) && $v !== '' && $v !== null) {
                    $match[$k] = $v;
                }
            }
            if (empty($match['score_a']) && !empty($fmRow->score_a)) {
                $match['score_a'] = $fmRow->score_a;
                $match['team_a_scores'] = $fmRow->score_a;
            }
            if (empty($match['score_b']) && !empty($fmRow->score_b)) {
                $match['score_b'] = $fmRow->score_b;
                $match['team_b_scores'] = $fmRow->score_b;
            }
            if (empty($match['result']) && !empty($fmRow->result_text)) {
                $match['result'] = $fmRow->result_text;
            }
            if (empty($match['series_name']) && !empty($fmRow->series_name)) {
                $match['series_name'] = $fmRow->series_name;
            }
        }

        if ($cmsRow && is_array($cmsRow->scorecard_payload)) {
            $scPayload = $cmsRow->scorecard_payload;
            if (empty($match['scorecard']) && !empty($scPayload)) {
                $match['scorecard'] = $scPayload['innings'] ?? $scPayload;
            }
            if (empty($match['facts']) && !empty($scPayload['match_facts']) && is_array($scPayload['match_facts'])) {
                $match['facts'] = $scPayload['match_facts'];
            }
            if (empty($match['result']) && !empty($cmsRow->result_text)) {
                $match['result'] = $cmsRow->result_text;
            }
            if (empty($match['series_name']) && !empty($cmsRow->series_name)) {
                $match['series_name'] = $cmsRow->series_name;
            }
        }

        if ($managedRow) {
            if (empty($match['series_id']) && !empty($managedRow->series_id)) {
                $match['series_id'] = $managedRow->series_id;
            }
            if (empty($match['series_name']) && !empty($managedRow->series_name)) {
                $match['series_name'] = $managedRow->series_name;
            }
        }

        return $match;
    }

    /**
     * Confirm match is genuinely completed/finished.
     */
    private function isGenuinelyFinishedStoryMatch(array $match): bool
    {
        if (!empty($match['is_live']) && empty($match['is_completed'])) {
            $result = trim((string) ($match['result'] ?? $match['result_text'] ?? ''));
            if ($result === '') {
                return false;
            }
        }

        return CompletedMatchController::isFinishedMatch($match)
            || CricketLiveApiService::isCompletedMatch($match)
            || MatchStateNormalizer::isFinished($match);
    }

    /**
     * Resolve the match completion or played timestamp in Asia/Kolkata (IST).
     */
    private function resolveStoryCompletionTimeIst(
        array $match,
        ?FinishedMatch $fmRow,
        ?CompletedMatchScorecard $cmsRow,
        ?ManagedMatch $managedRow,
        Carbon $nowIst
    ): ?Carbon {
        $explicitEnd = $this->parseDateToIst($match['completed_at'] ?? $match['finished_at'] ?? null, $nowIst);
        if ($explicitEnd !== null) {
            return $explicitEnd;
        }

        $scheduledEnd = $this->parseDateToIst($match['end_date'] ?? $match['raw']['end_date'] ?? $match['end_time'] ?? null, $nowIst);
        $startTime = $this->parseDateToIst(
            $match['start_time_ist'] ?? ($managedRow?->start_time_ist?->toIso8601String()) ?? $match['start_time'] ?? $match['match_date'] ?? $match['date_wise'] ?? $match['date'] ?? $match['raw']['date'] ?? null,
            $nowIst,
            isset($match['start_time_ist']) || $managedRow?->start_time_ist !== null ? 'Asia/Kolkata' : 'UTC'
        );

        // Prefer DB archive timestamps when available, unless raw match dates show the match ended > 48h ago
        $archiveCandidates = [
            $fmRow?->archived_at,
            $fmRow?->fetched_at,
            $fmRow?->updated_at,
            $cmsRow?->updated_at,
            $cmsRow?->created_at,
        ];
        foreach ($archiveCandidates as $ts) {
            $parsed = $this->parseDateToIst($ts, $nowIst);
            if ($parsed !== null) {
                $anchor = $scheduledEnd ?? $startTime;
                if ($anchor !== null && $anchor->lt($nowIst->copy()->subHours(48))) {
                    return $scheduledEnd ?? $startTime;
                }
                return $parsed;
            }
        }

        $serverTs = $this->parseDateToIst($match['server_updated_at'] ?? $match['match_updated_at'] ?? $match['updated_at'] ?? null, $nowIst);
        if ($serverTs !== null) {
            $anchor = $scheduledEnd ?? $startTime;
            if ($anchor !== null && $anchor->lt($nowIst->copy()->subHours(48))) {
                return $scheduledEnd ?? $startTime;
            }
            return $serverTs;
        }

        if ($scheduledEnd !== null) {
            // If match already finished before scheduled end window (within +4h), treat nowIst as completion time
            if ($scheduledEnd->gt($nowIst) && $scheduledEnd->lte($nowIst->copy()->addHours(4)) && ($startTime === null || $startTime->lte($nowIst))) {
                return $nowIst->copy();
            }
            return $scheduledEnd;
        }

        return $startTime;
    }

    private function parseDateToIst(mixed $value, Carbon $nowIst, string $defaultTz = 'UTC'): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->setTimezone('Asia/Kolkata');
        }

        if (is_numeric($value)) {
            $ts = (int) $value;
            if ($ts <= 0) {
                return null;
            }
            if ($ts > 9999999999) {
                $ts = (int) floor($ts / 1000);
            }
            return Carbon::createFromTimestamp($ts, 'Asia/Kolkata');
        }

        if (!is_string($value)) {
            return null;
        }

        $raw = trim($value);
        if ($raw === '' || in_array(strtolower($raw), ['upcoming', 'tbd', 'n/a', '-'], true)) {
            return null;
        }

        try {
            $hasExplicitTz = (bool) preg_match('/(GMT|UTC|IST|[+-]\d{2}:?\d{2}|Z)$/i', $raw);
            $parsed = $hasExplicitTz
                ? Carbon::parse($raw)
                : Carbon::parse($raw, $defaultTz);
            $parsed->setTimezone('Asia/Kolkata');

            // Handle yearless date strings like "Nov 25, 05:00 GMT" across Dec/Jan boundary
            if (!preg_match('/\b\d{4}\b/', $raw) && $parsed->gt($nowIst->copy()->addDays(2))) {
                $parsed->subYear();
            }

            return $parsed;
        } catch (\Throwable) {
            return null;
        }
    }

    private function formatStoryScore(array $formatted, string $normalizedScore, string $side): string
    {
        $rawKey = "raw_score_{$side}";
        $overKey = "team_{$side}_over";
        $rawScore = trim((string) ($formatted[$rawKey] ?? ''));

        if (!MatchStateNormalizer::isEmptyScore($rawScore)) {
            return CricketMatchFormatter::normalizeScoreString($rawScore);
        }

        $score = trim($normalizedScore);
        if (MatchStateNormalizer::isEmptyScore($score)) {
            return '-';
        }

        $score = CricketMatchFormatter::normalizeScoreString($score);
        $over = trim((string) ($formatted[$overKey] ?? ''));
        if ($over !== '' && !str_contains($score, '(') && !str_contains($score, '&')) {
            $score .= " ({$over} ov)";
        }

        return $score;
    }

    private function extractStoryResultText(array $match, array $formatted): string
    {
        $candidates = [
            $formatted['result'] ?? null,
            $match['result'] ?? null,
            $match['result_text'] ?? null,
            $match['match_result'] ?? null,
            $formatted['status_note'] ?? null,
            $match['status_note'] ?? null,
            $match['raw']['status_detail'] ?? null,
            $formatted['status'] ?? null,
            $match['raw']['status'] ?? null,
        ];

        $genericFallback = '';
        foreach ($candidates as $cand) {
            if (!is_string($cand)) {
                continue;
            }
            $clean = trim($cand);
            if ($clean === '') {
                continue;
            }
            if (in_array(strtolower($clean), ['complete', 'completed', 'finished', 'result', '3'], true)) {
                $genericFallback = 'Match Completed';
                continue;
            }
            return $clean;
        }

        return $genericFallback;
    }

    private function extractStoryWinnerName(
        array $match,
        string $resultText,
        string $teamA,
        string $teamAShort,
        string $teamB,
        string $teamBShort
    ): string {
        $explicit = trim((string) ($match['winner_name'] ?? $match['winner'] ?? $match['winning_team'] ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }

        if (preg_match('/^(.+?)\s+(?:won\s+by|won\b|beat|defeated)\b/i', $resultText, $m)) {
            $candidate = trim($m[1]);
            foreach ([$teamA, $teamAShort] as $aLabel) {
                if ($aLabel !== '' && strcasecmp($candidate, $aLabel) === 0) {
                    return $teamA;
                }
            }
            foreach ([$teamB, $teamBShort] as $bLabel) {
                if ($bLabel !== '' && strcasecmp($candidate, $bLabel) === 0) {
                    return $teamB;
                }
            }
            return $candidate;
        }

        return '';
    }

    private function extractStoryTossText(array $match, ?CompletedMatchScorecard $cmsRow, ?ManagedMatch $managedRow): ?string
    {
        $scPayload = ($cmsRow && is_array($cmsRow->scorecard_payload)) ? $cmsRow->scorecard_payload : [];
        $candidates = [
            $match['toss_text'] ?? null,
            $match['toss'] ?? null,
            $match['toss_decision'] ?? null,
            $match['facts']['toss'] ?? null,
            $match['match_facts']['toss'] ?? null,
            $scPayload['toss'] ?? null,
            $scPayload['match_facts']['toss'] ?? null,
            $match['raw']['toss'] ?? null,
            $managedRow?->toss_text,
        ];

        foreach ($candidates as $cand) {
            if (!is_string($cand)) {
                continue;
            }
            $clean = trim($cand);
            if ($clean !== '' && !CricketLiveApiService::isUndecidedToss($clean)) {
                return $clean;
            }
        }

        return null;
    }

    private function extractManOfTheMatch(array $match, ?CompletedMatchScorecard $cmsRow): ?string
    {
        $scPayload = ($cmsRow && is_array($cmsRow->scorecard_payload)) ? $cmsRow->scorecard_payload : [];
        $sources = [
            $match,
            is_array($match['facts'] ?? null) ? $match['facts'] : [],
            is_array($match['match_facts'] ?? null) ? $match['match_facts'] : [],
            is_array($match['raw'] ?? null) ? $match['raw'] : [],
            $scPayload,
            is_array($scPayload['match_facts'] ?? null) ? $scPayload['match_facts'] : [],
            is_array($match['scorecard'] ?? null) ? $match['scorecard'] : [],
        ];

        $keys = [
            'man_of_the_match',
            'man_of_match',
            'man_of_match_player',
            'player_of_the_match',
            'player_of_match',
            'potm',
            'mom',
            'manOfTheMatch',
            'playerOfTheMatch',
        ];

        foreach ($sources as $src) {
            foreach ($keys as $key) {
                if (!isset($src[$key])) {
                    continue;
                }
                $val = $src[$key];
                if (is_array($val)) {
                    $val = $val['name'] ?? $val['player_name'] ?? $val['full_name'] ?? $val['player'] ?? '';
                }
                if (is_string($val)) {
                    $clean = trim($val);
                    if ($clean !== '' && !in_array(strtolower($clean), ['tbd', 'n/a', '-', 'null', 'none', 'na'], true)) {
                        return $clean;
                    }
                }
            }
        }

        return null;
    }

    private function sanitizeFlagUrl(mixed $url): ?string
    {
        if (!is_string($url)) {
            return null;
        }
        $clean = trim($url);
        return $clean !== '' ? $clean : null;
    }

    private function formatCompletedAgo(Carbon $completedAtIst, Carbon $nowIst): string
    {
        $mins = max(0, (int) $completedAtIst->diffInMinutes($nowIst));
        if ($mins < 1) {
            return 'Just now';
        }
        if ($mins < 60) {
            return "{$mins}m ago";
        }
        $hours = (int) floor($mins / 60);
        return "{$hours}h ago";
    }
}
