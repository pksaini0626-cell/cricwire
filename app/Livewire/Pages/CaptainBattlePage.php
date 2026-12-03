<?php

namespace App\Livewire\Pages;

use App\Models\Friendship;
use App\Models\SquadBattle;
use App\Models\User;
use App\Services\CricGemsService;
use App\Services\SquadBattleService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class CaptainBattlePage extends Component
{
    public string $matchFilter = 'today';
    public ?int $selectedOpponentId = null;
    public ?string $selectedMatchId = null;
    public int $selectedTeamSize = 5;

    public ?string $challengeError = null;
    public ?string $challengeSuccess = null;

    public function mount(CricGemsService $cricGemsService): void
    {
        if (Auth::check()) {
            $cricGemsService->syncOnAuthenticatedVisit(Auth::user());
        }
    }

    public function setMatchFilter(string $filter): void
    {
        $this->matchFilter = $filter === 'top10' ? 'top10' : 'today';
        $this->selectedMatchId = null;
        $this->challengeError = null;
    }

    public function selectOpponent(int $friendId): void
    {
        $this->selectedOpponentId = $friendId;
        $this->challengeError = null;
    }

    public function selectTeamSize(int $size): void
    {
        $this->selectedTeamSize = $size === 3 ? 3 : 5;
        $this->challengeError = null;
    }

    public function sendChallenge(SquadBattleService $battleService): void
    {
        $this->challengeError = null;
        $this->challengeSuccess = null;

        $user = Auth::user();
        if (!$user) {
            $this->challengeError = 'Please sign in with Google first.';
            return;
        }

        if (!$this->selectedOpponentId) {
            $this->challengeError = 'Please select a friend to challenge.';
            return;
        }

        if (!$this->selectedMatchId) {
            $this->challengeError = 'Please select an upcoming match.';
            return;
        }

        $eligibleMatches = $battleService->getEligibleUpcomingMatches('all');
        $matchData = null;
        foreach ($eligibleMatches as $m) {
            if ((string) ($m['match_id'] ?? $m['id'] ?? '') === (string) $this->selectedMatchId) {
                $matchData = $m;
                break;
            }
        }

        if (!$matchData) {
            $this->challengeError = 'Selected match is no longer eligible or available.';
            return;
        }

        try {
            $battleService->createChallenge(
                $user,
                User::findOrFail($this->selectedOpponentId),
                $matchData,
                $this->selectedTeamSize
            );
        } catch (\RuntimeException $e) {
            $this->challengeError = $e->getMessage();
            return;
        }

        $this->challengeSuccess = 'Challenge sent! Waiting for your friend to accept.';
        $this->selectedOpponentId = null;
        $this->selectedMatchId = null;
    }

    public function acceptChallenge(int $battleId, SquadBattleService $battleService): void
    {
        $this->challengeError = null;
        $user = Auth::user();
        if (!$user) {
            return;
        }

        $battle = SquadBattle::find($battleId);
        if (!$battle) {
            $this->challengeError = 'Battle not found.';
            return;
        }

        try {
            $battleService->acceptChallenge($battle, $user);
        } catch (\RuntimeException $e) {
            $this->challengeError = $e->getMessage();
            return;
        }

        $this->redirect(route('games.battle.show', $battle->slug), navigate: true);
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
        } catch (\RuntimeException $e) {
            $this->challengeError = $e->getMessage();
            return;
        }
        $this->challengeSuccess = 'Challenge declined.';
    }

    public function render(SquadBattleService $battleService)
    {
        $currentUser = Auth::user();
        $friends = collect();
        $incomingChallenges = collect();
        $myActiveBattles = collect();
        $myPastBattles = collect();

        if ($currentUser) {
            $acceptedFriendships = Friendship::with(['sender', 'receiver'])
                ->where('status', 'accepted')
                ->where(function ($q) use ($currentUser) {
                    $q->where('sender_id', $currentUser->id)
                        ->orWhere('receiver_id', $currentUser->id);
                })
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

        $eligibleMatches = $battleService->getEligibleUpcomingMatches($this->matchFilter);

        $publicBattles = SquadBattle::with(['challenger', 'opponent', 'winner'])
            ->whereIn('status', [SquadBattle::STATUS_LOCKED_LIVE, SquadBattle::STATUS_SETTLED])
            ->latest('id')
            ->limit(12)
            ->get();

        $seoData = [
            'title' => 'Captain Squad Battle (1v1 Friends) | Cricwire',
            'description' => 'Challenge a friend on any upcoming T20 or ODI match. Draft 5v5 or 3v3 players live and earn 1 CricGem per run!',
            'canonical' => route('games.captain-battle'),
        ];

        return view('livewire.pages.captain-battle-page', [
            'user' => $currentUser,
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
