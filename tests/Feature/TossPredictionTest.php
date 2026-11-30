<?php

namespace Tests\Feature;

use App\Livewire\Pages\GamesHub;
use App\Models\CricGemTransaction;
use App\Models\ManagedMatch;
use App\Models\TossPrediction;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\TossPredictionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class TossPredictionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_games_hub_renders_both_toss_prediction_and_squad_battle_tabs(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 30, 14, 0, 0, 'Asia/Kolkata'));

        $user = User::factory()->create([
            'cric_gems' => 500,
            'player_code' => 'CW-123456',
            'last_streak_date' => '2026-11-30',
        ]);

        ManagedMatch::create([
            'match_id' => 990001,
            'series_name' => 'Test Series',
            'match_desc' => '1st T20I',
            'format' => 'T20',
            'team_a' => 'India',
            'team_b' => 'Australia',
            'state' => 'Upcoming',
            'start_time_ist' => '2026-11-30 19:00:00',
            'is_covered' => true,
            'series_skipped' => false,
        ]);

        Livewire::actingAs($user)
            ->test(GamesHub::class)
            ->assertSee('Toss Prediction (Solo • 2x Gems)')
            ->assertSee('Captain Squad Battle (1v1 Friends)')
            ->call('selectTossMatch', '990001')
            ->assertSee('India vs Australia')
            ->assertSee('Lock Toss Prediction')
            ->call('selectTossTeam', 'India')
            ->call('selectTossEntryGems', 50)
            ->call('lockTossPrediction')
            ->assertSee('Toss Prediction locked!')
            ->call('switchGameTab', 'battle')
            ->assertSee('Start a New Captain Battle');

        $this->assertDatabaseHas('toss_predictions', [
            'user_id' => $user->id,
            'match_id' => '990001',
            'predicted_team' => 'India',
            'entry_gems' => 50,
            'status' => TossPrediction::STATUS_PENDING,
        ]);
    }

    public function test_entry_window_cutoff_rejects_within_five_minutes_of_start_and_when_toss_decided(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 30, 18, 55, 0, 'Asia/Kolkata'));

        $user = User::factory()->create(['cric_gems' => 500]);
        $service = app(TossPredictionService::class);

        $matchAtCutoff = [
            'match_id' => '990002',
            'match_title' => 'India vs England',
            'format' => 'T20',
            'team_a' => 'India',
            'team_b' => 'England',
            'start_time_ist' => '2026-11-30 19:00:00',
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Entry window closed');
        $service->submitPrediction($user, $matchAtCutoff, 'India', 50);
    }

    public function test_decided_toss_rejects_new_prediction(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 30, 18, 0, 0, 'Asia/Kolkata'));

        $user = User::factory()->create(['cric_gems' => 500]);
        $service = app(TossPredictionService::class);

        $matchWithToss = [
            'match_id' => '990003',
            'match_title' => 'India vs South Africa',
            'format' => 'ODI',
            'team_a' => 'India',
            'team_b' => 'South Africa',
            'toss' => 'India won the toss and elected to bat first',
            'start_time_ist' => '2026-11-30 19:00:00',
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Toss result has already been announced');
        $service->submitPrediction($user, $matchWithToss, 'India', 50);
    }

    public function test_valid_submission_deducts_gems_logs_passbook_and_blocks_duplicate_entry(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 30, 18, 0, 0, 'Asia/Kolkata'));

        $user = User::factory()->create(['cric_gems' => 300]);
        $service = app(TossPredictionService::class);

        $matchData = [
            'match_id' => '990004',
            'match_title' => 'Chennai Super Kings vs Mumbai Indians',
            'format' => 'T20',
            'team_a' => 'Chennai Super Kings',
            'team_b' => 'Mumbai Indians',
            'start_time_ist' => '2026-11-30 19:30:00',
        ];

        $prediction = $service->submitPrediction($user, $matchData, 'Chennai Super Kings', 100);

        $this->assertSame(TossPrediction::STATUS_PENDING, $prediction->status);
        $this->assertSame(100, $prediction->entry_gems);
        $this->assertSame('Chennai Super Kings', $prediction->predicted_team);

        $user->refresh();
        $this->assertSame(200, $user->cric_gems);

        $tx = CricGemTransaction::where('user_id', $user->id)
            ->where('type', 'toss_prediction_entry')
            ->first();
        $this->assertNotNull($tx);
        $this->assertSame(-100, $tx->amount);
        $this->assertSame(200, $tx->balance_after);

        // Duplicate entry on same match must be rejected
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('already placed a Toss Prediction');
        $service->submitPrediction($user, $matchData, 'Mumbai Indians', 50);
    }

    public function test_invalid_entry_tier_and_insufficient_balance_are_rejected(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 30, 18, 0, 0, 'Asia/Kolkata'));

        $user = User::factory()->create(['cric_gems' => 40]);
        $service = app(TossPredictionService::class);

        $matchData = [
            'match_id' => '990005',
            'match_title' => 'Pakistan vs New Zealand',
            'format' => 'T20',
            'team_a' => 'Pakistan',
            'team_b' => 'New Zealand',
            'start_time_ist' => '2026-11-30 20:00:00',
        ];

        try {
            $service->submitPrediction($user, $matchData, 'Pakistan', 25);
            $this->fail('Expected invalid entry tier exception.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('valid CricGems entry tier', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Insufficient CricGems balance');
        $service->submitPrediction($user, $matchData, 'Pakistan', 50);
    }

    public function test_auto_settlement_credits_2x_for_winner_zero_for_loser_and_sends_bell_notifications(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 30, 18, 0, 0, 'Asia/Kolkata'));

        $winner = User::factory()->create(['cric_gems' => 500]);
        $loser = User::factory()->create(['cric_gems' => 500]);
        $service = app(TossPredictionService::class);

        $matchData = [
            'match_id' => '990006',
            'match_title' => 'India vs Australia',
            'format' => 'ODI',
            'team_a' => 'India',
            'team_b' => 'Australia',
            'start_time_ist' => '2026-11-30 19:00:00',
        ];

        $winPred = $service->submitPrediction($winner, $matchData, 'India', 200);
        $losePred = $service->submitPrediction($loser, $matchData, 'Australia', 50);

        $settled = $service->settleMatchToss('990006', 'India won the toss and elected to bat first');
        $this->assertSame(2, $settled);

        $winner->refresh();
        $loser->refresh();
        $winPred->refresh();
        $losePred->refresh();

        // Winner: 500 - 200 + 400 = 700
        $this->assertSame(700, $winner->cric_gems);
        $this->assertSame(TossPrediction::STATUS_WON, $winPred->status);
        $this->assertSame(400, $winPred->payout_gems);
        $this->assertSame('India', $winPred->actual_toss_winner);

        $winTx = CricGemTransaction::where('user_id', $winner->id)
            ->where('type', 'toss_prediction_win')
            ->first();
        $this->assertNotNull($winTx);
        $this->assertSame(400, $winTx->amount);
        $this->assertSame(700, $winTx->balance_after);

        $winNotif = UserNotification::where('user_id', $winner->id)->first();
        $this->assertNotNull($winNotif);
        $this->assertStringContainsString('Toss Prediction Won! +400 CricGems', $winNotif->title);

        // Loser: 500 - 50 = 450
        $this->assertSame(450, $loser->cric_gems);
        $this->assertSame(TossPrediction::STATUS_LOST, $losePred->status);
        $this->assertSame(0, $losePred->payout_gems);
        $this->assertSame('India', $losePred->actual_toss_winner);

        $loseNotif = UserNotification::where('user_id', $loser->id)->first();
        $this->assertNotNull($loseNotif);
        $this->assertStringContainsString('Toss Prediction Result: India won the toss.', $loseNotif->title);
    }

    public function test_abandoned_without_toss_refunds_100_percent_entry_gems(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 30, 18, 0, 0, 'Asia/Kolkata'));

        $user = User::factory()->create(['cric_gems' => 500]);
        $service = app(TossPredictionService::class);

        $matchData = [
            'match_id' => '990007',
            'match_title' => 'England vs Sri Lanka',
            'format' => 'T20',
            'team_a' => 'England',
            'team_b' => 'Sri Lanka',
            'start_time_ist' => '2026-11-30 19:00:00',
        ];

        $pred = $service->submitPrediction($user, $matchData, 'England', 500);
        $user->refresh();
        $this->assertSame(0, $user->cric_gems);

        $settled = $service->settleMatchToss('990007', 'Match abandoned due to rain without toss', true);
        $this->assertSame(1, $settled);

        $user->refresh();
        $pred->refresh();

        $this->assertSame(500, $user->cric_gems);
        $this->assertSame(TossPrediction::STATUS_REFUNDED, $pred->status);
        $this->assertSame(500, $pred->payout_gems);

        $refundTx = CricGemTransaction::where('user_id', $user->id)
            ->where('type', 'toss_prediction_refund')
            ->first();
        $this->assertNotNull($refundTx);
        $this->assertSame(500, $refundTx->amount);
        $this->assertSame(500, $refundTx->balance_after);
    }
}
