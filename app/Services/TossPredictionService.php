<?php

namespace App\Services;

use App\Helpers\CricketMatchFormatter;
use App\Models\CompletedMatchScorecard;
use App\Models\FinishedMatch;
use App\Models\ManagedMatch;
use App\Models\TossPrediction;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Cricket\CricketLiveApiService;
use App\Services\Cricket\MatchStateNormalizer;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class TossPredictionService
{
    public function __construct(
        protected CricketLiveApiService $apiService,
        protected CricGemsService $cricGemsService
    ) {}

    /**
     * Load upcoming matches open for Toss Prediction (locks at start_time_ist - 5 mins).
     * Uses cached feeds and local DB only (0 external API calls).
     */
    public function getOpenMatchesForToss(string $filter = 'today', ?int $userId = null): array
    {
        $nowIst = Carbon::now('Asia/Kolkata');
        $todayDate = $nowIst->toDateString();
        $resolvedUserId = $userId ?? Auth::id();

        $mergedById = [];

        // 1. Load from Redis home upcoming + static JSON fallback
        $feedUpcoming = [];
        try {
            $homeData = $this->apiService->getHomeFromRedis();
            $feedUpcoming = $homeData['upcoming'] ?? [];
        } catch (\Throwable) {
            $feedUpcoming = [];
        }
        if (empty($feedUpcoming)) {
            $staticHomeFile = public_path('live-data/home.json');
            if (file_exists($staticHomeFile)) {
                $decoded = json_decode(@file_get_contents($staticHomeFile), true);
                if (is_array($decoded) && !empty($decoded['upcoming'])) {
                    $feedUpcoming = $decoded['upcoming'];
                }
            }
        }

        foreach ($this->apiService->filterAllowedMatches($feedUpcoming) as $rawMatch) {
            if (!is_array($rawMatch)) {
                continue;
            }
            $formatted = CricketMatchFormatter::formatMatchForCard($rawMatch);
            $mId = (string) ($formatted['match_id'] ?? $formatted['id'] ?? '');
            if ($mId !== '') {
                $mergedById[$mId] = $formatted;
            }
        }

        // 2. Load/merge from managed_matches table (covered & not skipped)
        $managedRows = ManagedMatch::query()
            ->where('is_covered', true)
            ->where('series_skipped', false)
            ->whereNotNull('start_time_ist')
            ->where('start_time_ist', '>', $nowIst->copy()->addMinutes(5)->format('Y-m-d H:i:s'))
            ->orderBy('start_time_ist')
            ->get();

        $managedById = [];
        foreach ($managedRows as $mm) {
            $mId = (string) $mm->match_id;
            $managedById[$mId] = $mm;

            $base = $mergedById[$mId] ?? [];
            $teamA = $base['team_a'] ?? $mm->team_a ?: 'Team A';
            $teamB = $base['team_b'] ?? $mm->team_b ?: 'Team B';

            $mergedById[$mId] = array_merge($base, [
                'match_id' => $mId,
                'id' => $mId,
                'series_name' => $base['series_name'] ?? $mm->series_name,
                'series' => $base['series'] ?? $mm->series_name,
                'match_desc' => $base['match_desc'] ?? $mm->match_desc ?? $mm->match_number ?? 'Match',
                'format' => $mm->format ?: ($base['format'] ?? ''),
                'team_a' => $teamA,
                'team_b' => $teamB,
                'team_a_short' => $base['team_a_short'] ?? CricketLiveApiService::generateTeamShort($teamA),
                'team_b_short' => $base['team_b_short'] ?? CricketLiveApiService::generateTeamShort($teamB),
                'team_a_img' => $base['team_a_img'] ?? '',
                'team_b_img' => $base['team_b_img'] ?? '',
                'state' => $mm->state ?: ($base['state'] ?? 'Upcoming'),
                'toss' => $mm->toss_text ?: ($base['toss'] ?? ''),
                'toss_fetched' => (bool) $mm->toss_fetched,
                'start_time_ist' => $mm->start_time_ist->format('Y-m-d H:i:s'),
            ]);
        }

        $eligible = [];

        foreach ($mergedById as $match) {
            if (MatchStateNormalizer::isFinished($match) || MatchStateNormalizer::isLive($match)) {
                continue;
            }

            $mId = (string) ($match['match_id'] ?? '');
            if ($mId === '') {
                continue;
            }

            $managed = $managedById[$mId] ?? null;
            if ($this->isTossAlreadyDecidedLocally($mId, $match, $managed)) {
                continue;
            }

            $startIst = $this->resolveStartTimeIst($match);
            if ($startIst === null) {
                continue;
            }

            $locksAtIst = $startIst->copy()->subMinutes(5);
            if ($nowIst->gte($locksAtIst)) {
                continue;
            }

            if ($filter === 'today' && $startIst->toDateString() !== $todayDate) {
                continue;
            }

            $teamA = trim((string) ($match['team_a'] ?? 'Team A'));
            $teamB = trim((string) ($match['team_b'] ?? 'Team B'));
            if ($teamA === '' || $teamB === '' || strcasecmp($teamA, $teamB) === 0) {
                continue;
            }

            $teamAShort = trim((string) ($match['team_a_short'] ?? CricketLiveApiService::generateTeamShort($teamA)));
            $teamBShort = trim((string) ($match['team_b_short'] ?? CricketLiveApiService::generateTeamShort($teamB)));
            $formatLabel = $this->normalizeMatchFormat($match);

            $eligible[] = [
                'match_id' => $mId,
                'match_title' => "{$teamA} vs {$teamB}",
                'short_title' => "{$teamAShort} vs {$teamBShort}",
                'format' => $formatLabel,
                'series_name' => (string) ($match['series_name'] ?? $match['series'] ?? 'Cricket Series'),
                'match_desc' => (string) ($match['match_desc'] ?? 'Match'),
                'team_a' => $teamA,
                'team_b' => $teamB,
                'team_a_short' => $teamAShort,
                'team_b_short' => $teamBShort,
                'team_a_img' => (string) ($match['team_a_img'] ?? ''),
                'team_b_img' => (string) ($match['team_b_img'] ?? ''),
                'venue' => (string) ($match['venue'] ?? ''),
                'start_time_ist' => $startIst->format('Y-m-d H:i:s'),
                'start_timestamp' => $startIst->timestamp,
                'ist_time_label' => $startIst->format('d M, h:i A') . ' IST',
                'start_clock_label' => $startIst->format('h:i A') . ' IST',
                'locks_at_ist' => $locksAtIst->format('Y-m-d H:i:s'),
                'locks_at_timestamp' => $locksAtIst->timestamp,
                'locks_at_label' => $locksAtIst->format('h:i A') . ' IST',
                'user_prediction' => null,
            ];
        }

        usort($eligible, fn (array $a, array $b) => $a['start_timestamp'] <=> $b['start_timestamp']);

        if ($filter === 'top10') {
            $eligible = array_slice($eligible, 0, 10);
        }

        if ($resolvedUserId && !empty($eligible)) {
            $matchIds = array_column($eligible, 'match_id');
            $existingPredictions = TossPrediction::where('user_id', $resolvedUserId)
                ->whereIn('match_id', $matchIds)
                ->get()
                ->keyBy('match_id');

            foreach ($eligible as &$item) {
                $pred = $existingPredictions->get($item['match_id']);
                if ($pred) {
                    $item['user_prediction'] = [
                        'id' => $pred->id,
                        'predicted_team' => $pred->predicted_team,
                        'entry_gems' => (int) $pred->entry_gems,
                        'payout_gems' => (int) $pred->payout_gems,
                        'status' => $pred->status,
                    ];
                }
            }
            unset($item);
        }

        return array_values($eligible);
    }

    /**
     * Validate and submit a Solo Toss Prediction, atomically deducting entry CricGems.
     */
    public function submitPrediction(User $user, array $matchData, string $selectedTeam, int $entryGems): TossPrediction
    {
        if (!in_array($entryGems, TossPrediction::ALLOWED_ENTRY_TIERS, true)) {
            throw new RuntimeException('Please choose a valid CricGems entry tier (5, 50, 100, 200, or 500).');
        }

        $matchId = trim((string) ($matchData['match_id'] ?? $matchData['id'] ?? ''));
        if ($matchId === '') {
            throw new RuntimeException('Selected match is invalid.');
        }

        $teamA = trim((string) ($matchData['team_a'] ?? ''));
        $teamB = trim((string) ($matchData['team_b'] ?? ''));
        if ($teamA === '' || $teamB === '') {
            throw new RuntimeException('Match team details are unavailable.');
        }

        $canonicalTeam = $this->matchSelectedTeam($selectedTeam, $teamA, $teamB);
        if ($canonicalTeam === null) {
            throw new RuntimeException('Selected team must be either ' . $teamA . ' or ' . $teamB . '.');
        }

        $managed = is_numeric($matchId) ? ManagedMatch::where('match_id', (int) $matchId)->first() : null;
        if ($this->isTossAlreadyDecidedLocally($matchId, $matchData, $managed)) {
            throw new RuntimeException('Toss result has already been announced for this match. Entries are closed.');
        }

        $startIst = $this->resolveStartTimeIst($matchData);
        if ($startIst === null && $managed && $managed->start_time_ist) {
            $startIst = Carbon::parse($managed->start_time_ist->format('Y-m-d H:i:s'), 'Asia/Kolkata');
        }
        if ($startIst === null) {
            throw new RuntimeException('Match start time could not be verified.');
        }

        $locksAt = $startIst->copy()->subMinutes(5);
        if (Carbon::now('Asia/Kolkata')->gte($locksAt)) {
            throw new RuntimeException('Entry window closed! Toss predictions lock 5 minutes before match start (' . $locksAt->format('h:i A') . ' IST).');
        }

        $matchTitle = trim((string) ($matchData['match_title'] ?? "{$teamA} vs {$teamB}"));
        $matchFormat = $this->normalizeMatchFormat($matchData);

        try {
            return DB::transaction(function () use (
                $user,
                $matchId,
                $matchTitle,
                $matchFormat,
                $teamA,
                $teamB,
                $canonicalTeam,
                $entryGems,
                $startIst,
                $locksAt
            ) {
                $lockedUser = User::where('id', $user->id)->lockForUpdate()->firstOrFail();

                $alreadyPredicted = TossPrediction::where('user_id', $lockedUser->id)
                    ->where('match_id', $matchId)
                    ->lockForUpdate()
                    ->exists();

                if ($alreadyPredicted) {
                    throw new RuntimeException('You have already placed a Toss Prediction for this match.');
                }

                if ((int) $lockedUser->cric_gems < $entryGems) {
                    throw new RuntimeException("Insufficient CricGems balance. You need {$entryGems} CricGems to enter.");
                }

                $prediction = TossPrediction::create([
                    'user_id' => $lockedUser->id,
                    'match_id' => $matchId,
                    'match_title' => mb_substr($matchTitle, 0, 200),
                    'match_format' => $matchFormat !== '' ? mb_substr($matchFormat, 0, 30) : null,
                    'team_a' => mb_substr($teamA, 0, 100),
                    'team_b' => mb_substr($teamB, 0, 100),
                    'predicted_team' => mb_substr($canonicalTeam, 0, 100),
                    'entry_gems' => $entryGems,
                    'payout_gems' => 0,
                    'status' => TossPrediction::STATUS_PENDING,
                    'match_starts_at' => $startIst,
                    'locks_at' => $locksAt,
                ]);

                $this->cricGemsService->debit(
                    $lockedUser,
                    $entryGems,
                    'toss_prediction_entry',
                    "Toss Prediction Entry: {$matchTitle} ({$canonicalTeam})",
                    TossPrediction::class,
                    $prediction->id
                );

                $user->cric_gems = $lockedUser->cric_gems;

                return $prediction;
            });
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                throw new RuntimeException('You have already placed a Toss Prediction for this match.');
            }
            throw $e;
        }
    }

    /**
     * Auto-settle all pending Toss Predictions for a match using local/cached match data (0 extra API calls).
     *
     * @return int Number of predictions settled in this call.
     */
    public function settleMatchToss(string $matchId, ?string $rawTossText = null, bool $isAbandonedWithoutToss = false): int
    {
        $matchId = trim($matchId);
        if ($matchId === '') {
            return 0;
        }

        $pendingIds = TossPrediction::where('match_id', $matchId)
            ->where('status', TossPrediction::STATUS_PENDING)
            ->pluck('id');

        if ($pendingIds->isEmpty()) {
            return 0;
        }

        $localSnapshot = $this->resolveLocalTossAndStatus($matchId, $rawTossText);
        $resolvedToss = $localSnapshot['toss_text'];
        $abandoned = $isAbandonedWithoutToss || ($localSnapshot['is_abandoned'] && !CricketLiveApiService::isDecidedToss($resolvedToss));

        if ($abandoned) {
            return $this->refundPendingPredictions($pendingIds->all(), $resolvedToss);
        }

        if (!CricketLiveApiService::isDecidedToss($resolvedToss)) {
            return 0;
        }

        $settledCount = 0;

        foreach ($pendingIds as $predictionId) {
            try {
                $didSettle = DB::transaction(function () use ($predictionId, $resolvedToss) {
                    $locked = TossPrediction::where('id', $predictionId)->lockForUpdate()->first();
                    if (!$locked || $locked->status !== TossPrediction::STATUS_PENDING) {
                        return false;
                    }

                    $winnerName = $this->resolveTossWinnerFromText($resolvedToss, $locked->team_a, $locked->team_b);
                    if ($winnerName === null) {
                        Log::warning('TossPredictionService: Could not match toss winner to teams', [
                            'prediction_id' => $locked->id,
                            'match_id' => $locked->match_id,
                            'toss_text' => $resolvedToss,
                            'team_a' => $locked->team_a,
                            'team_b' => $locked->team_b,
                        ]);
                        return false;
                    }

                    $isWin = strcasecmp($winnerName, $locked->predicted_team) === 0;
                    $cleanTossText = mb_substr(trim($resolvedToss), 0, 255);

                    if ($isWin) {
                        $payout = (int) $locked->entry_gems * 2;
                        $lockedUser = User::where('id', $locked->user_id)->lockForUpdate()->first();

                        if ($lockedUser) {
                            $this->cricGemsService->credit(
                                $lockedUser,
                                $payout,
                                'toss_prediction_win',
                                "Toss Prediction Won (2x): {$locked->match_title} ({$winnerName} won the toss)",
                                TossPrediction::class,
                                $locked->id
                            );
                        }

                        $locked->update([
                            'status' => TossPrediction::STATUS_WON,
                            'payout_gems' => $payout,
                            'actual_toss_winner' => mb_substr($winnerName, 0, 100),
                            'toss_decision_text' => $cleanTossText,
                            'settled_at' => now(),
                        ]);

                        UserNotification::create([
                            'user_id' => $locked->user_id,
                            'type' => UserNotification::TYPE_TOSS_PREDICTION_RESULT,
                            'title' => "🪙 Toss Prediction Won! +{$payout} CricGems",
                            'body' => "{$cleanTossText} ({$locked->match_title}). 2x virtual CricGems credited!",
                            'action_url' => route('games.index'),
                        ]);
                    } else {
                        $locked->update([
                            'status' => TossPrediction::STATUS_LOST,
                            'payout_gems' => 0,
                            'actual_toss_winner' => mb_substr($winnerName, 0, 100),
                            'toss_decision_text' => $cleanTossText,
                            'settled_at' => now(),
                        ]);

                        UserNotification::create([
                            'user_id' => $locked->user_id,
                            'type' => UserNotification::TYPE_TOSS_PREDICTION_RESULT,
                            'title' => "🪙 Toss Prediction Result: {$winnerName} won the toss.",
                            'body' => "{$cleanTossText} ({$locked->match_title}). You picked {$locked->predicted_team}.",
                            'action_url' => route('games.index'),
                        ]);
                    }

                    return true;
                });

                if ($didSettle) {
                    $settledCount++;
                }
            } catch (\Throwable $e) {
                Log::error("TossPredictionService: settlement failed for prediction {$predictionId}: " . $e->getMessage());
            }
        }

        return $settledCount;
    }

    /**
     * Sweep any pending predictions whose match has reached lock/start time using local data (0 API calls).
     */
    public function settleAllPendingFromLocalData(): int
    {
        $matchIds = TossPrediction::where('status', TossPrediction::STATUS_PENDING)
            ->where(function ($q) {
                $q->whereNull('locks_at')
                    ->orWhere('locks_at', '<=', now());
            })
            ->distinct()
            ->pluck('match_id');

        $total = 0;
        foreach ($matchIds as $matchId) {
            $total += $this->settleMatchToss((string) $matchId);
        }

        return $total;
    }

    /**
     * Refund pending predictions when a match is abandoned/cancelled without toss.
     */
    protected function refundPendingPredictions(array $predictionIds, string $reasonText = ''): int
    {
        $refundedCount = 0;
        $cleanReason = trim($reasonText) !== ''
            ? mb_substr(trim($reasonText), 0, 255)
            : 'Match abandoned or cancelled without toss';

        foreach ($predictionIds as $predictionId) {
            try {
                $didRefund = DB::transaction(function () use ($predictionId, $cleanReason) {
                    $locked = TossPrediction::where('id', $predictionId)->lockForUpdate()->first();
                    if (!$locked || $locked->status !== TossPrediction::STATUS_PENDING) {
                        return false;
                    }

                    $refundAmount = (int) $locked->entry_gems;
                    $lockedUser = User::where('id', $locked->user_id)->lockForUpdate()->first();

                    if ($lockedUser && $refundAmount > 0) {
                        $this->cricGemsService->credit(
                            $lockedUser,
                            $refundAmount,
                            'toss_prediction_refund',
                            "Toss Prediction Refund: {$locked->match_title} (Match abandoned/cancelled)",
                            TossPrediction::class,
                            $locked->id
                        );
                    }

                    $locked->update([
                        'status' => TossPrediction::STATUS_REFUNDED,
                        'payout_gems' => $refundAmount,
                        'toss_decision_text' => $cleanReason,
                        'settled_at' => now(),
                    ]);

                    UserNotification::create([
                        'user_id' => $locked->user_id,
                        'type' => UserNotification::TYPE_TOSS_PREDICTION_RESULT,
                        'title' => "🪙 Toss Prediction Refunded (+{$refundAmount} CricGems)",
                        'body' => "{$locked->match_title} was abandoned or cancelled without a toss. Your {$refundAmount} CricGems entry was refunded.",
                        'action_url' => route('games.index'),
                    ]);

                    return true;
                });

                if ($didRefund) {
                    $refundedCount++;
                }
            } catch (\Throwable $e) {
                Log::error("TossPredictionService: refund failed for prediction {$predictionId}: " . $e->getMessage());
            }
        }

        return $refundedCount;
    }

    /**
     * Inspect local files, Redis caches, and DB records for toss text and abandonment status (0 API calls).
     *
     * @return array{toss_text: string, is_abandoned: bool}
     */
    protected function resolveLocalTossAndStatus(string $matchId, ?string $rawTossText = null): array
    {
        $candidates = [];
        if ($rawTossText !== null && trim($rawTossText) !== '') {
            $candidates[] = trim($rawTossText);
        }

        $statusSignals = [];

        if (is_numeric($matchId)) {
            $managed = ManagedMatch::where('match_id', (int) $matchId)->first();
            if ($managed) {
                if (!empty($managed->toss_text)) {
                    $candidates[] = trim((string) $managed->toss_text);
                }
                if (!empty($managed->state)) {
                    $statusSignals[] = (string) $managed->state;
                }
            }
        }

        try {
            $cachedFacts = Cache::get("cricket:facts:{$matchId}");
            if (is_array($cachedFacts) && !empty($cachedFacts['toss'])) {
                $candidates[] = trim((string) $cachedFacts['toss']);
            }

            foreach (["cricket:live_match_payload:{$matchId}", "cricket:redis:match:{$matchId}"] as $cacheKey) {
                $cachedMatch = Cache::get($cacheKey);
                if (is_array($cachedMatch)) {
                    $this->collectMatchTossAndStatusSignals($cachedMatch, $candidates, $statusSignals);
                }
            }
        } catch (\Throwable) {
        }

        $publicJsonPath = public_path("live-data/match-{$matchId}.json");
        if (file_exists($publicJsonPath)) {
            $decoded = json_decode(@file_get_contents($publicJsonPath), true);
            if (is_array($decoded)) {
                $this->collectMatchTossAndStatusSignals($decoded, $candidates, $statusSignals);
            }
        }

        $preMatchPath = "match-cache/pre-match-{$matchId}.json";
        if (Storage::disk('local')->exists($preMatchPath)) {
            $preData = json_decode(Storage::disk('local')->get($preMatchPath), true);
            if (is_array($preData)) {
                $this->collectMatchTossAndStatusSignals($preData, $candidates, $statusSignals);
            }
        }

        $finished = FinishedMatch::where('match_id', $matchId)->first();
        if ($finished) {
            if (!empty($finished->result_text)) {
                $statusSignals[] = (string) $finished->result_text;
            }
            $payload = is_array($finished->match_data) && !empty($finished->match_data)
                ? $finished->match_data
                : ($finished->match_json ?? []);
            if (is_array($payload)) {
                $this->collectMatchTossAndStatusSignals($payload, $candidates, $statusSignals);
            }
        }

        $cms = CompletedMatchScorecard::where('match_id', $matchId)->first();
        if ($cms) {
            if (!empty($cms->result_text)) {
                $statusSignals[] = (string) $cms->result_text;
            }
            if (is_array($cms->scorecard_payload)) {
                $scFacts = is_array($cms->scorecard_payload['match_facts'] ?? null) ? $cms->scorecard_payload['match_facts'] : [];
                if (!empty($cms->scorecard_payload['toss'])) {
                    $candidates[] = trim((string) $cms->scorecard_payload['toss']);
                }
                if (!empty($scFacts['toss'])) {
                    $candidates[] = trim((string) $scFacts['toss']);
                }
            }
        }

        $decidedToss = '';
        foreach ($candidates as $cand) {
            if ($cand !== '' && CricketLiveApiService::isDecidedToss($cand)) {
                $decidedToss = $cand;
                break;
            }
        }

        $isAbandoned = false;
        foreach (array_merge($statusSignals, $candidates) as $sig) {
            $lower = strtolower(trim((string) $sig));
            if ($lower === '') {
                continue;
            }
            if (preg_match('/\b(abandoned|abandon|cancelled|canceled|no result|washed out|called off)\b/i', $lower)) {
                $isAbandoned = true;
                break;
            }
        }

        return [
            'toss_text' => $decidedToss !== '' ? $decidedToss : ($candidates[0] ?? ''),
            'is_abandoned' => $isAbandoned,
        ];
    }

    protected function collectMatchTossAndStatusSignals(array $payload, array &$candidates, array &$statusSignals): void
    {
        foreach (['toss', 'toss_decision', 'toss_text'] as $key) {
            if (!empty($payload[$key]) && is_string($payload[$key])) {
                $candidates[] = trim($payload[$key]);
            }
        }
        if (!empty($payload['facts']['toss']) && is_string($payload['facts']['toss'])) {
            $candidates[] = trim($payload['facts']['toss']);
        }
        foreach (['state', 'status', 'match_status', 'result', 'result_text', 'status_note'] as $key) {
            if (!empty($payload[$key]) && is_string($payload[$key])) {
                $statusSignals[] = trim($payload[$key]);
            }
        }
    }

    /**
     * Check local match state/caches to reject entries once toss is already decided.
     */
    protected function isTossAlreadyDecidedLocally(string $matchId, array $matchData, ?ManagedMatch $managed = null): bool
    {
        $candidates = [
            $matchData['toss'] ?? null,
            $matchData['toss_decision'] ?? null,
            $matchData['toss_text'] ?? null,
            $matchData['facts']['toss'] ?? null,
        ];

        if ($managed && !empty($managed->toss_text)) {
            $candidates[] = $managed->toss_text;
        }

        try {
            $cachedFacts = Cache::get("cricket:facts:{$matchId}");
            if (is_array($cachedFacts) && !empty($cachedFacts['toss'])) {
                $candidates[] = $cachedFacts['toss'];
            }
        } catch (\Throwable) {
        }

        foreach ($candidates as $cand) {
            if (is_string($cand) && CricketLiveApiService::isDecidedToss($cand)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parse winning team name from raw toss text and match it cleanly against Team A or Team B.
     */
    public function resolveTossWinnerFromText(string $rawTossText, string $teamA, string $teamB): ?string
    {
        $cleanText = trim($rawTossText);
        if ($cleanText === '') {
            return null;
        }

        $candidate = '';
        if (preg_match('/^(.+?)\s+won\s+(?:the\s+)?toss\b/i', $cleanText, $matches)) {
            $candidate = trim($matches[1]);
        } elseif (preg_match('/^(.+?)\s+(?:opt|opted|elect|elected|chose|choose|decided)\s+to\b/i', $cleanText, $matches)) {
            $candidate = trim($matches[1]);
        } else {
            $candidate = $cleanText;
        }

        $candidateNorm = $this->normalizeTeamString($candidate);
        $normA = $this->normalizeTeamString($teamA);
        $normB = $this->normalizeTeamString($teamB);

        if ($candidateNorm === '' || $normA === '' || $normB === '') {
            return null;
        }

        // 1. Exact full-name match
        if ($candidateNorm === $normA) {
            return $teamA;
        }
        if ($candidateNorm === $normB) {
            return $teamB;
        }

        // 2. Exact short-code / abbreviation match
        $aliasesA = $this->buildTeamAliases($teamA);
        $aliasesB = $this->buildTeamAliases($teamB);

        $inA = in_array($candidateNorm, $aliasesA, true);
        $inB = in_array($candidateNorm, $aliasesB, true);
        if ($inA && !$inB) {
            return $teamA;
        }
        if ($inB && !$inA) {
            return $teamB;
        }

        // 3. Longest-alias word-boundary / contains match against candidate (and full text fallback)
        $scoreA = $this->bestAliasMatchScore($candidateNorm, $aliasesA);
        $scoreB = $this->bestAliasMatchScore($candidateNorm, $aliasesB);

        if ($scoreA === 0 && $scoreB === 0) {
            $fullNorm = $this->normalizeTeamString($cleanText);
            $scoreA = $this->bestAliasMatchScore($fullNorm, $aliasesA);
            $scoreB = $this->bestAliasMatchScore($fullNorm, $aliasesB);
        }

        if ($scoreA > $scoreB && $scoreA > 0) {
            return $teamA;
        }
        if ($scoreB > $scoreA && $scoreB > 0) {
            return $teamB;
        }

        return null;
    }

    protected function bestAliasMatchScore(string $haystack, array $aliases): int
    {
        $best = 0;
        foreach ($aliases as $alias) {
            if ($alias === '' || mb_strlen($alias) < 2) {
                continue;
            }
            if (preg_match('/\b' . preg_quote($alias, '/') . '\b/u', $haystack)) {
                $best = max($best, mb_strlen($alias) + 100);
            } elseif (mb_strlen($alias) >= 4 && str_contains($haystack, $alias)) {
                $best = max($best, mb_strlen($alias));
            }
        }

        return $best;
    }

    protected function buildTeamAliases(string $teamName): array
    {
        $norm = $this->normalizeTeamString($teamName);
        if ($norm === '') {
            return [];
        }

        $aliases = [$norm];

        $generatedShort = $this->normalizeTeamString(CricketLiveApiService::generateTeamShort($teamName));
        if ($generatedShort !== '') {
            $aliases[] = $generatedShort;
        }

        $words = preg_split('/\s+/', $norm) ?: [];
        if (count($words) > 1) {
            $initials = implode('', array_map(fn ($w) => mb_substr($w, 0, 1), $words));
            if (mb_strlen($initials) >= 2) {
                $aliases[] = $initials;
            }
        }

        // Strip common suffixes like "women", "a", "u19" ONLY as secondary fallback if base name is distinct
        return array_values(array_unique(array_filter($aliases)));
    }

    protected function normalizeTeamString(string $value): string
    {
        $clean = preg_replace('/[^a-z0-9\s]/i', ' ', mb_strtolower(trim($value)));
        return trim((string) preg_replace('/\s+/', ' ', (string) $clean));
    }

    protected function matchSelectedTeam(string $selectedTeam, string $teamA, string $teamB): ?string
    {
        $cleanSelected = trim($selectedTeam);
        if ($cleanSelected === '') {
            return null;
        }

        if (strcasecmp($cleanSelected, $teamA) === 0) {
            return $teamA;
        }
        if (strcasecmp($cleanSelected, $teamB) === 0) {
            return $teamB;
        }

        $normSel = $this->normalizeTeamString($cleanSelected);
        if ($normSel === $this->normalizeTeamString($teamA)) {
            return $teamA;
        }
        if ($normSel === $this->normalizeTeamString($teamB)) {
            return $teamB;
        }

        return null;
    }

    protected function normalizeMatchFormat(array $match): string
    {
        $rawFormat = strtoupper(trim((string) (
            $match['format']
            ?? $match['match_format']
            ?? $match['raw']['match_format']
            ?? $match['raw']['format']
            ?? $match['match_type']
            ?? ''
        )));

        if ($rawFormat === 'T20I') {
            return 'T20';
        }

        return $rawFormat !== '' ? $rawFormat : 'MATCH';
    }

    protected function resolveStartTimeIst(array $match): ?Carbon
    {
        $rawIst = $match['start_time_ist'] ?? null;
        if (!empty($rawIst) && is_string($rawIst)) {
            try {
                return Carbon::parse($rawIst, 'Asia/Kolkata');
            } catch (\Throwable) {
            }
        }

        $parsed = $this->apiService->parseMatchStartToIst($match);
        if ($parsed !== null) {
            return $parsed;
        }

        foreach (['start_time', 'match_date', 'date'] as $key) {
            if (!empty($match[$key]) && is_string($match[$key])) {
                try {
                    return Carbon::parse($match[$key])->timezone('Asia/Kolkata');
                } catch (\Throwable) {
                }
            }
        }

        return null;
    }
}
