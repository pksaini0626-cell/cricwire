<?php

namespace App\Livewire\Pages;

use App\Models\Friendship;
use App\Models\SquadBattle;
use App\Models\TossPrediction;
use App\Models\User;
use App\Services\CricGemsService;
use App\Services\SquadBattleService;
use App\Services\TossPredictionService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class GamesHub extends Component
{
    public string $activeGameTab = 'toss';

    // Solo Toss Prediction state
    public string $tossMatchFilter = 'today';
    public ?string $tossMatchId = null;
    public ?string $tossPredictedTeam = null;
    public int $tossEntryGems = 50;
    public ?string $tossError = null;
    public ?string $tossSuccess = null;

    // 1v1 Captain Squad Battle state
    public string $matchFilter = 'today';
    public ?int $selectedOpponentId = null;
    public ?string $selectedMatchId = null;
    public int $selectedTeamSize = 5;

    public string $captainUsernameInput = '';
    public bool $editingUsername = false;
    public ?string $usernameMessage = null;
    public ?string $usernameError = null;

    public ?string $challengeError = null;
    public ?string $challengeSuccess = null;

    public function mount(CricGemsService $cricGemsService): void
    {
        $requestedGame = strtolower(trim((string) request()->query('game', '')));
        if ($requestedGame === 'battle') {
            $this->activeGameTab = 'battle';
        } elseif ($requestedGame === 'toss') {
            $this->activeGameTab = 'toss';
        }

        if (Auth::check()) {
            $user = Auth::user();
            $cricGemsService->syncOnAuthenticatedVisit($user);
            $this->captainUsernameInput = (string) ($user->captain_username ?? '');
        }
    }

    public function switchGameTab(string $tab): void
    {
        $this->activeGameTab = $tab === 'battle' ? 'battle' : 'toss';
        $this->tossError = null;
        $this->challengeError = null;
    }

    public function setTossMatchFilter(string $filter): void
    {
        $this->tossMatchFilter = $filter === 'top10' ? 'top10' : 'today';
        $this->tossMatchId = null;
        $this->tossPredictedTeam = null;
        $this->tossError = null;
    }

    public function selectTossMatch(string $matchId): void
    {
        $this->tossMatchId = $matchId;
        $this->tossPredictedTeam = null;
        $this->tossError = null;
        $this->tossSuccess = null;
    }

    public function selectTossTeam(string $team): void
    {
        $this->tossPredictedTeam = trim($team);
        $this->tossError = null;
    }

    public function selectTossEntryGems(int $gems): void
    {
        if (in_array($gems, TossPrediction::ALLOWED_ENTRY_TIERS, true)) {
            $this->tossEntryGems = $gems;
            $this->tossError = null;
        }
    }

    public function lockTossPrediction(TossPredictionService $tossService): void
    {
        $this->tossError = null;
        $this->tossSuccess = null;

        $user = Auth::user();
        if (!$user) {
            $this->tossError = 'Please sign in with Google to lock a Toss Prediction.';
            return;
        }

        if (!$this->tossMatchId) {
            $this->tossError = 'Please select an upcoming match first.';
            return;
        }

        if (!$this->tossPredictedTeam) {
            $this->tossError = 'Please pick which team will win the toss.';
            return;
        }

        $matches = $tossService->getOpenMatchesForToss($this->tossMatchFilter, $user->id);
        $selectedMatch = collect($matches)->firstWhere('match_id', (string) $this->tossMatchId);
        if (!$selectedMatch && $this->tossMatchFilter !== 'top10') {
            $selectedMatch = collect($tossService->getOpenMatchesForToss('top10', $user->id))
                ->firstWhere('match_id', (string) $this->tossMatchId);
        }

        if (!$selectedMatch) {
            $this->tossError = 'This match has reached its 5-minute pre-match lock or toss has already occurred.';
            return;
        }

        try {
            $prediction = $tossService->submitPrediction(
                $user,
                $selectedMatch,
                $this->tossPredictedTeam,
                $this->tossEntryGems
            );

            $potentialWin = (int) $prediction->entry_gems * 2;
            $this->tossSuccess = "Toss Prediction locked! {$prediction->predicted_team} for {$prediction->match_title} ({$prediction->entry_gems} CricGems → Win {$potentialWin} CricGems).";
            $this->tossPredictedTeam = null;
        } catch (\Throwable $e) {
            $this->tossError = $e->getMessage();
        }
    }

    public function setMatchFilter(string $filter): void
    {
        $this->matchFilter = $filter === 'top10' ? 'top10' : 'today';
        $this->selectedMatchId = null;
    }

    public function selectOpponent(int $opponentId): void
    {
        $this->selectedOpponentId = $opponentId;
        $this->challengeError = null;
    }

    public function selectMatch(string $matchId): void
    {
        $this->selectedMatchId = $matchId;
        $this->challengeError = null;
    }

    public function selectTeamSize(int $size): void
    {
        $this->selectedTeamSize = $size === 3 ? 3 : 5;
    }

    public function toggleUsernameEditor(): void
    {
        $this->editingUsername = !$this->editingUsername;
        $this->usernameMessage = null;
        $this->usernameError = null;
        if ($this->editingUsername && Auth::check()) {
            $this->captainUsernameInput = (string) (Auth::user()->captain_username ?? '');
        }
    }

    public function saveCaptainUsername(): void
    {
        $this->usernameMessage = null;
        $this->usernameError = null;

        $user = Auth::user();
        if (!$user) {
            return;
        }

        $cleaned = trim($this->captainUsernameInput);
        if (!preg_match('/^[A-Za-z0-9_]{3,24}$/', $cleaned)) {
            $this->usernameError = 'Captain Username must be 3–24 characters using letters, numbers, and underscores only.';
            return;
        }

        $exists = User::whereRaw('LOWER(captain_username) = ?', [strtolower($cleaned)])
            ->where('id', '!=', $user->id)
            ->exists();

        if ($exists) {
            $this->usernameError = 'This Captain Username is already taken. Please pick another.';
            return;
        }

        $user->update(['captain_username' => $cleaned]);
        $this->editingUsername = false;
        $this->usernameMessage = "Captain Username updated to {$cleaned}!";
    }

    public function sendChallenge(SquadBattleService $battleService)
    {
        $this->challengeError = null;
        $this->challengeSuccess = null;

        $user = Auth::user();
        if (!$user) {
            $this->challengeError = 'Please sign in with Google to challenge a Captain.';
            return null;
        }

        if (!$this->selectedOpponentId) {
            $this->challengeError = 'Step 1: Please select a friend to challenge.';
            return null;
        }

        if (!$this->selectedMatchId) {
            $this->challengeError = 'Step 2: Please select an upcoming T20 or ODI match.';
            return null;
        }

        $opponent = User::find($this->selectedOpponentId);
        if (!$opponent) {
            $this->challengeError = 'Selected opponent was not found.';
            return null;
        }

        $matches = $battleService->getEligibleUpcomingMatches($this->matchFilter);
        $selectedMatch = collect($matches)->firstWhere('match_id', (string) $this->selectedMatchId);
        if (!$selectedMatch && $this->matchFilter !== 'top10') {
            $selectedMatch = collect($battleService->getEligibleUpcomingMatches('top10'))->firstWhere('match_id', (string) $this->selectedMatchId);
        }

        if (!$selectedMatch) {
            $this->challengeError = 'Selected match is no longer eligible or has already reached its 5-minute pre-match lock.';
            return null;
        }

        try {
            $battle = $battleService->createChallenge($user, $opponent, $selectedMatch, $this->selectedTeamSize);
            return $this->redirect(route('games.battle.show', $battle->slug), navigate: true);
        } catch (\Throwable $e) {
            $this->challengeError = $e->getMessage();
            return null;
        }
    }

    public function acceptChallenge(int $battleId, SquadBattleService $battleService)
    {
        $this->challengeError = null;
        $user = Auth::user();
        if (!$user) {
            return null;
        }

        $battle = SquadBattle::find($battleId);
        if (!$battle) {
            $this->challengeError = 'Battle could not be found.';
            return null;
        }

        try {
            $accepted = $battleService->acceptChallenge($battle, $user);
            return $this->redirect(route('games.battle.show', $accepted->slug), navigate: true);
        } catch (\Throwable $e) {
            $this->challengeError = $e->getMessage();
            return null;
        }
    }

    public function declineChallenge(int $battleId, SquadBattleService $battleService): void
    {
        $this->challengeError = null;
        $user = Auth::user();
        if (!$user) {
            return;
        }

        $battle = SquadBattle::find($battleId);
        if (!$battle) {
            return;
        }

        try {
            $battleService->declineChallenge($battle, $user);
            $this->challengeSuccess = 'Challenge declined.';
        } catch (\Throwable $e) {
            $this->challengeError = $e->getMessage();
        }
    }

    public function render(SquadBattleService $battleService, TossPredictionService $tossService)
    {
        $currentUser = Auth::user()?->fresh();

        $friends = collect();
        $incomingChallenges = collect();
        $myActiveBattles = collect();
        $myPastBattles = collect();
        $myTossPredictions = collect();

        if ($currentUser) {
            // Settle any pending solo toss predictions from local/cached toss data (0 API calls)
            $pendingTossMatchIds = TossPrediction::where('user_id', $currentUser->id)
                ->where('status', TossPrediction::STATUS_PENDING)
                ->distinct()
                ->pluck('match_id');
            foreach ($pendingTossMatchIds as $pmId) {
                $tossService->settleMatchToss((string) $pmId);
            }
            $currentUser = $currentUser->fresh();

            $myTossPredictions = TossPrediction::where('user_id', $currentUser->id)
                ->latest('id')
                ->limit(25)
                ->get();

            $acceptedFriendships = Friendship::with(['sender', 'receiver'])
                ->where('status', Friendship::STATUS_ACCEPTED)
                ->where(function ($q) use ($currentUser) {
                    $q->where('sender_id', $currentUser->id)
                        ->orWhere('receiver_id', $currentUser->id);
                })
                ->latest('accepted_at')
                ->get();

            $friends = $acceptedFriendships->map(function (Friendship $f) use ($currentUser) {
                return (int) $f->sender_id === (int) $currentUser->id ? $f->receiver : $f->sender;
            })->filter()->values();

            $userBattles = SquadBattle::with(['challenger', 'opponent', 'winner'])
                ->where(function ($q) use ($currentUser) {
                    $q->where('challenger_id', $currentUser->id)
                        ->orWhere('opponent_id', $currentUser->id);
                })
                ->latest('id')
                ->limit(30)
                ->get();

            // Expire any stale pending/drafting battles cleanly
            foreach ($userBattles as $ub) {
                if (in_array($ub->status, [SquadBattle::STATUS_PENDING_ACCEPT, SquadBattle::STATUS_DRAFTING], true) && !$ub->isBeforeLock()) {
                    $battleService->expireIfIncomplete($ub);
                    $ub->refresh();
                }
            }

            $incomingChallenges = $userBattles->filter(function (SquadBattle $b) use ($currentUser) {
                return (int) $b->opponent_id === (int) $currentUser->id
                    && $b->status === SquadBattle::STATUS_PENDING_ACCEPT
                    && $b->isBeforeLock();
            })->values();

            $myActiveBattles = $userBattles->filter(function (SquadBattle $b) use ($currentUser) {
                if ($b->status === SquadBattle::STATUS_PENDING_ACCEPT && (int) $b->challenger_id === (int) $currentUser->id) {
                    return true;
                }
                return in_array($b->status, [SquadBattle::STATUS_DRAFTING, SquadBattle::STATUS_LOCKED_LIVE], true);
            })->values();

            $myPastBattles = $userBattles->filter(function (SquadBattle $b) {
                return in_array($b->status, [
                    SquadBattle::STATUS_SETTLED,
                    SquadBattle::STATUS_DECLINED,
                    SquadBattle::STATUS_EXPIRED_INCOMPLETE,
                ], true);
            })->values();
        }

        $tossMatches = $tossService->getOpenMatchesForToss($this->tossMatchFilter, $currentUser?->id);
        if ($this->tossMatchId !== null && !collect($tossMatches)->contains('match_id', (string) $this->tossMatchId)) {
            $this->tossMatchId = null;
            $this->tossPredictedTeam = null;
        }
        if ($this->tossMatchId === null && !empty($tossMatches)) {
            $firstOpen = collect($tossMatches)->first(fn ($m) => empty($m['user_prediction']));
            $this->tossMatchId = (string) ($firstOpen['match_id'] ?? $tossMatches[0]['match_id']);
        }

        $eligibleMatches = $battleService->getEligibleUpcomingMatches($this->matchFilter);

        $publicBattles = SquadBattle::with(['challenger', 'opponent', 'winner'])
            ->whereIn('status', [SquadBattle::STATUS_LOCKED_LIVE, SquadBattle::STATUS_SETTLED])
            ->latest('id')
            ->limit(12)
            ->get();

        $seoData = [
            'title' => 'Cricket Games Hub — Toss Prediction & Captain Squad Battle | Cricwire',
            'description' => 'Play Solo Toss Prediction to win 2x virtual CricGems, or challenge friends to 5v5 / 3v3 Captain vs Captain Squad Runs Battles on Cricwire!',
            'canonical' => route('games.index'),
        ];

        return view('livewire.pages.games-hub', [
            'user' => $currentUser,
            'tossMatches' => $tossMatches,
            'myTossPredictions' => $myTossPredictions,
            'tossEntryTiers' => TossPrediction::ALLOWED_ENTRY_TIERS,
            'friends' => $friends,
            'eligibleMatches' => $eligibleMatches,
            'incomingChallenges' => $incomingChallenges,
            'myActiveBattles' => $myActiveBattles,
            'myPastBattles' => $myPastBattles,
            'publicBattles' => $publicBattles,
        ])->layout('layouts.app', [
            'seoData' => $seoData,
            'title' => $seoData['title'],
        ]);
    }
}
