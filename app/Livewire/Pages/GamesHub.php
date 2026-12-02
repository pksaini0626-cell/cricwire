<?php

namespace App\Livewire\Pages;

use App\Models\SquadBattle;
use App\Services\CricGemsService;
use App\Services\SquadBattleService;
use App\Services\TossPredictionService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class GamesHub extends Component
{
    public string $captainUsernameInput = '';
    public bool $editingUsername = false;
    public ?string $usernameMessage = null;
    public ?string $usernameError = null;

    public function mount(CricGemsService $cricGemsService): void
    {
        if (Auth::check()) {
            $user = Auth::user();
            $cricGemsService->syncOnAuthenticatedVisit($user);
            $this->captainUsernameInput = (string) ($user->captain_username ?? '');
        }
    }

    public function toggleUsernameEditor(): void
    {
        $this->editingUsername = !$this->editingUsername;
        $this->usernameError = null;
        $this->usernameMessage = null;
    }

    public function saveCaptainUsername(): void
    {
        $this->usernameError = null;
        $this->usernameMessage = null;

        $user = Auth::user();
        if (!$user) {
            return;
        }

        $clean = preg_replace('/[^A-Za-z0-9_.-]/', '', trim($this->captainUsernameInput));
        if (strlen((string) $clean) < 3 || strlen((string) $clean) > 24) {
            $this->usernameError = 'Captain username must be 3–24 characters (letters, numbers, _ . -).';
            return;
        }

        $exists = \App\Models\User::where('captain_username', $clean)
            ->where('id', '!=', $user->id)
            ->exists();

        if ($exists) {
            $this->usernameError = 'That Captain username is already taken.';
            return;
        }

        $user->captain_username = $clean;
        $user->save();

        $this->captainUsernameInput = $clean;
        $this->editingUsername = false;
        $this->usernameMessage = 'Captain username updated!';
    }

    public function render(TossPredictionService $tossService, SquadBattleService $battleService)
    {
        $currentUser = Auth::user();

        $openTossMatches = $tossService->getOpenMatchesForToss('top10', $currentUser?->id);
        $openTossMatchesCount = count($openTossMatches);

        $pendingChallengesCount = 0;
        $activeBattlesCount = 0;

        if ($currentUser) {
            $userBattles = SquadBattle::where(function ($q) use ($currentUser) {
                $q->where('challenger_id', $currentUser->id)
                    ->orWhere('opponent_id', $currentUser->id);
            })->latest('id')->limit(30)->get();

            foreach ($userBattles as $ub) {
                if (in_array($ub->status, [SquadBattle::STATUS_PENDING_ACCEPT, SquadBattle::STATUS_DRAFTING], true) && !$ub->isBeforeLock()) {
                    $battleService->expireIfIncomplete($ub);
                    $ub->refresh();
                }
            }

            $pendingChallengesCount = $userBattles->filter(function (SquadBattle $b) use ($currentUser) {
                return (int) $b->opponent_id === (int) $currentUser->id
                    && $b->status === SquadBattle::STATUS_PENDING_ACCEPT
                    && $b->isBeforeLock();
            })->count();

            $activeBattlesCount = $userBattles->filter(function (SquadBattle $b) use ($currentUser) {
                if ($b->status === SquadBattle::STATUS_PENDING_ACCEPT && (int) $b->challenger_id === (int) $currentUser->id) {
                    return true;
                }
                return in_array($b->status, [SquadBattle::STATUS_DRAFTING, SquadBattle::STATUS_LOCKED_LIVE], true);
            })->count();
        }

        $seoData = [
            'title' => 'Cricket Games Hub — Toss Prediction & Captain Squad Battle | Cricwire',
            'description' => 'Play Solo Toss Prediction to win 2x virtual CricGems, or challenge friends to 5v5 / 3v3 Captain vs Captain Squad Runs Battles on Cricwire!',
            'canonical' => route('games.index'),
        ];

        return view('livewire.pages.games-hub', [
            'user' => $currentUser,
            'openTossMatchesCount' => $openTossMatchesCount,
            'pendingChallengesCount' => $pendingChallengesCount,
            'activeBattlesCount' => $activeBattlesCount,
        ])->layout('layouts.app', [
            'seoData' => $seoData,
            'title' => $seoData['title'],
        ]);
    }
}
