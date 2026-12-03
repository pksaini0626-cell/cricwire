<?php

namespace App\Livewire\Pages;

use App\Models\TossPrediction;
use App\Services\CricGemsService;
use App\Services\TossPredictionService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class TossPredictionPage extends Component
{
    public string $tossMatchFilter = 'today';
    public ?string $selectedMatchId = null;
    public ?string $tossPredictedTeam = null;
    public int $selectedGems = 50;
    public ?string $tossError = null;
    public ?string $tossSuccess = null;

    public function mount(CricGemsService $cricGemsService): void
    {
        if (Auth::check()) {
            $cricGemsService->syncOnAuthenticatedVisit(Auth::user());
        }
    }

    public function setTossMatchFilter(string $filter): void
    {
        $this->tossMatchFilter = $filter === 'top10' ? 'top10' : 'today';
        $this->selectedMatchId = null;
        $this->tossPredictedTeam = null;
        $this->tossError = null;
        $this->tossSuccess = null;
    }

    public function updatedSelectedMatchId(): void
    {
        $this->tossPredictedTeam = null;
        $this->tossError = null;
        $this->tossSuccess = null;
    }

    public function selectTossTeam(string $team): void
    {
        $this->tossPredictedTeam = trim($team);
        $this->tossError = null;
    }

    public function updatedSelectedGems($value): void
    {
        $gems = (int) $value;
        if (!in_array($gems, TossPrediction::ALLOWED_ENTRY_TIERS, true)) {
            $this->selectedGems = 50;
        }
        $this->tossError = null;
    }

    public function lockTossPrediction(TossPredictionService $tossService): void
    {
        $this->tossError = null;
        $this->tossSuccess = null;

        $user = Auth::user();
        if (!$user) {
            $this->tossError = 'Please sign in with Google first to play Toss Prediction.';
            return;
        }

        if (!$this->selectedMatchId) {
            $this->tossError = 'Please select an upcoming match first.';
            return;
        }

        if (!$this->tossPredictedTeam) {
            $this->tossError = 'Please pick which team will win the toss.';
            return;
        }

        if (!in_array((int) $this->selectedGems, TossPrediction::ALLOWED_ENTRY_TIERS, true)) {
            $this->tossError = 'Please select a valid CricGems entry amount.';
            return;
        }

        $matches = $tossService->getOpenMatchesForToss($this->tossMatchFilter, $user->id);
        $matchData = collect($matches)->firstWhere('match_id', (string) $this->selectedMatchId);

        if (!$matchData || !is_array($matchData)) {
            $this->tossError = 'That match is no longer open for toss predictions.';
            return;
        }

        try {
            $prediction = $tossService->submitPrediction(
                $user,
                $matchData,
                $this->tossPredictedTeam,
                (int) $this->selectedGems
            );
        } catch (\RuntimeException $e) {
            $this->tossError = $e->getMessage();
            return;
        }

        $potentialReward = (int) $prediction->entry_gems * 2;
        $this->tossSuccess = "Locked! You predicted {$prediction->predicted_team} to win the toss for {$prediction->entry_gems} 💎 (Potential Win: {$potentialReward} 💎).";
        $this->tossPredictedTeam = null;
    }

    public function render(TossPredictionService $tossService)
    {
        $currentUser = Auth::user();
        $myTossPredictions = collect();

        if ($currentUser) {
            $myTossPredictions = TossPrediction::where('user_id', $currentUser->id)
                ->latest('id')
                ->limit(25)
                ->get();
        }

        $tossMatches = $tossService->getOpenMatchesForToss($this->tossMatchFilter, $currentUser?->id);
        if ($this->selectedMatchId !== null && !collect($tossMatches)->contains('match_id', (string) $this->selectedMatchId)) {
            $this->selectedMatchId = null;
            $this->tossPredictedTeam = null;
        }
        if ($this->selectedMatchId === null && !empty($tossMatches)) {
            $firstOpen = collect($tossMatches)->first(fn ($m) => empty($m['user_prediction']));
            $this->selectedMatchId = (string) ($firstOpen['match_id'] ?? $tossMatches[0]['match_id']);
        }

        $selectedMatch = collect($tossMatches)->firstWhere('match_id', (string) $this->selectedMatchId);

        $seoData = [
            'title' => 'Solo Toss Prediction — Win 2x Virtual CricGems | Cricwire',
            'description' => 'Predict which cricket team wins the toss before the 5-minute pre-match lock and win 2x virtual CricGems on Cricwire.',
            'canonical' => route('games.toss'),
        ];

        return view('livewire.pages.toss-prediction-page', [
            'user' => $currentUser,
            'tossMatches' => $tossMatches,
            'selectedMatch' => $selectedMatch,
            'myTossPredictions' => $myTossPredictions,
            'tossEntryTiers' => TossPrediction::ALLOWED_ENTRY_TIERS,
        ])->layout('layouts.app', [
            'seoData' => $seoData,
            'title' => $seoData['title'],
        ]);
    }
}
