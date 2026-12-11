<?php

namespace App\Http\Controllers\Cricket;

use App\Helpers\CricketMatchFormatter;
use App\Http\Controllers\Controller;
use App\Services\Cricket\CricketLiveApiService;
use App\Services\Cricket\MatchStateNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class LiveMatchController extends Controller
{
    public function __construct(
        protected CricketLiveApiService $apiService,
        protected FinishedMatchController $finishedController
    ) {}

    /**
     * Return ONLY active 'live' matches, excluding any archived finished matches
     * and auto-evicting newly finished matches to FinishedMatchController.
     */
    public function getLiveMatches(): array
    {
        $archivedIds = FinishedMatchController::getArchivedMatchIds();

        $homeData = $this->apiService->getHomeFromRedis();
        if (empty($homeData['live'])) {
            $staticHomeFile = public_path('live-data/home.json');
            if (file_exists($staticHomeFile)) {
                $decoded = json_decode(@file_get_contents($staticHomeFile), true);
                if (is_array($decoded) && !empty($decoded['live'])) {
                    $homeData['live'] = $decoded['live'];
                }
            }
        }

        $candidates = $this->apiService->filterAllowedMatches($homeData['live'] ?? []);
        $liveMatches = [];
        $seenIds = [];

        foreach ($candidates as $match) {
            if (!is_array($match)) {
                continue;
            }

            $matchId = (string) ($match['match_id'] ?? $match['id'] ?? '');
            if ($matchId === '' || isset($seenIds[$matchId])) {
                continue;
            }
            $seenIds[$matchId] = true;

            // Merge freshest synced detail payload from Redis/cache so homepage cards match detail latency
            $freshDetail = Cache::get("cricket:live_match_payload:{$matchId}") ?: Cache::get("cricket:redis:match:{$matchId}");
            if (is_array($freshDetail) && !empty($freshDetail)) {
                $match = array_merge($match, array_intersect_key($freshDetail, array_flip([
                    'score_a', 'score_b', 'score',
                    'team_a_scores', 'team_b_scores', 'team_a_score', 'team_b_score',
                    'team_a_over', 'team_b_over', 'over_a', 'over_b',
                    'status', 'statusText', 'status_note', 'need_run_ball', 'result', 'state',
                    'server_updated_at', 'updated_at', 'timestamp',
                ])));
            }

            $bucket = MatchStateNormalizer::classify($match, $archivedIds);

            if ($bucket === 'finished') {
                // Evict immediately from Live and archive to Finished
                $this->finishedController->archiveFromLive($match);
                continue;
            }

            if ($bucket !== 'live') {
                continue;
            }

            $match = $this->hydrateLiveScores($match, $matchId);
            $tossState = $this->apiService->resolveTossDisplayState($match, $match['facts'] ?? []);
            $match['show_toss_banner'] = $tossState['show_toss_banner'];
            $match['toss_status'] = $tossState['toss_status'];
            $match['toss_text'] = $tossState['toss_text'];
            if (in_array($tossState['toss_status'], ['decided', 'delayed'], true)) {
                $match['toss'] = $tossState['toss_text'];
            }
            $match['is_live'] = true;
            $match['is_completed'] = false;

            $liveMatches[] = CricketMatchFormatter::formatMatchForCard($match);
        }

        return $liveMatches;
    }

    /**
     * Hydrate missing Team A / Team B scores for active live matches (e.g., 2nd innings chase)
     * using cached scorecard data protected by Cache::lock and daily API quota guard.
     */
    protected function hydrateLiveScores(array $match, string $matchId): array
    {
        $scores = MatchStateNormalizer::normalizeScores($match, [], 'live');

        $needsScorecard = MatchStateNormalizer::isEmptyScore($scores['score_a'])
            || MatchStateNormalizer::isEmptyScore($scores['score_b']);

        $hasActiveChase = trim((string) ($match['need_run_ball'] ?? '')) !== ''
            || (int) ($match['target'] ?? $match['target_runs'] ?? 0) > 0;

        if ($needsScorecard && $hasActiveChase && !$this->apiService->isHardStopActive()) {
            $scorecard = Cache::remember("cricket:live_scorecard:{$matchId}", 10, function () use ($matchId) {
                $lock = Cache::lock("lock:live_scorecard:{$matchId}", 5);
                if ($lock->get()) {
                    try {
                        return $this->apiService->getScorecard($matchId) ?? [];
                    } catch (\Throwable $e) {
                        Log::warning("LiveMatchController: scorecard hydration failed for {$matchId}: " . $e->getMessage());
                        return [];
                    } finally {
                        $lock->release();
                    }
                }
                return [];
            });

            if (!empty($scorecard)) {
                $scores = MatchStateNormalizer::normalizeScores($match, $scorecard, 'live');
            }
        }

        $match['score_a'] = $scores['score_a'];
        $match['team_a_scores'] = $scores['score_a'];
        $match['score_b'] = $scores['score_b'];
        $match['team_b_scores'] = $scores['score_b'];

        return $match;
    }

    /**
     * GET /api/matches/live (and /api/live/home)
     */
    public function index(Request $request): JsonResponse
    {
        if (!$request->attributes->get('is_search_crawler') && !app()->bound('crawler_read_only_mode')) {
            Cache::put('active_site_visitor', now()->timestamp, 120);
        }

        $live = $this->getLiveMatches();

        return response()
            ->json([
                'status' => true,
                'live' => $live,
                'count' => count($live),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * GET /api/matches/live/{matchId} (and /api/live/match/{matchId})
     */
    public function show(string|int $matchId, Request $request): JsonResponse
    {
        $matchKey = (string) $matchId;

        if (!$request->attributes->get('is_search_crawler') && !app()->bound('crawler_read_only_mode')) {
            Cache::put('active_site_visitor', now()->timestamp, 120);
            Cache::put("watching:match:{$matchKey}", now()->timestamp, 45);
            Cache::put("cricket:match_watched:{$matchKey}", now()->timestamp, 45);
        }

        if (config('services.cricketapi.provider') === 'api-cricket.com') {
            $data = app(\App\Services\Cricket\ApiCricketService::class)->getMatchDetail($matchKey);
            return response()
                ->json($data)
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        }

        $archivedIds = FinishedMatchController::getArchivedMatchIds();
        if (isset($archivedIds[$matchKey])) {
            return $this->finishedController->show($matchKey);
        }

        $includeCommentary = $request->boolean('include_commentary');
        $data = $this->apiService->getFastMatchData($matchKey, $includeCommentary) ?? [];

        if (!empty($data) && MatchStateNormalizer::classify($data, $archivedIds) === 'finished') {
            $archived = $this->finishedController->archiveFromLive($data);
            return response()
                ->json($archived)
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        }

        if (!empty($data)) {
            $bucket = MatchStateNormalizer::classify($data, $archivedIds);
            $scores = MatchStateNormalizer::normalizeScores($data, $data['scorecard'] ?? [], $bucket === 'live' ? 'live' : 'upcoming');
            $data['score_a'] = $scores['score_a'];
            $data['team_a_scores'] = $scores['score_a'];
            $data['score_b'] = $scores['score_b'];
            $data['team_b_scores'] = $scores['score_b'];
            $tossState = $this->apiService->resolveTossDisplayState($data, $data['facts'] ?? []);
            $data['show_toss_banner'] = $tossState['show_toss_banner'];
            $data['toss_status'] = $tossState['toss_status'];
            $data['toss_text'] = $tossState['toss_text'];
            if (in_array($tossState['toss_status'], ['decided', 'delayed'], true)) {
                $data['toss'] = $tossState['toss_text'];
            }
            $data['is_live'] = ($bucket === 'live');
            $data['is_completed'] = false;
            if (empty($data['recent_balls']) || !is_array($data['recent_balls']) || !isset($data['recent_balls'][0]['event_type'])) {
                $data['recent_balls'] = $this->apiService->extractRecentBalls(
                    is_array($data['commentary'] ?? null) ? $data['commentary'] : ($data['recent_balls'] ?? []),
                    is_array($data['over_history'] ?? $data['overHistory'] ?? $data['recent_overs'] ?? null)
                        ? ($data['over_history'] ?? $data['overHistory'] ?? $data['recent_overs'])
                        : [],
                    18
                );
            }
            if (!$includeCommentary) {
                unset($data['commentary']);
            }
            $data['server_updated_at'] = $data['server_updated_at'] ?? ($data['updated_at'] ?? now()->toIso8601String());
            $data['server_fetched_at'] = $data['server_updated_at'];
            $data['poll_interval_ms'] = $data['poll_interval_ms'] ?? ($bucket === 'live' ? 8000 : 15000);
        }

        return response()
            ->json($data)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }
}
