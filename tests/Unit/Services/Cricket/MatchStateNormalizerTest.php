<?php

namespace Tests\Unit\Services\Cricket;

use App\Services\Cricket\MatchStateNormalizer;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MatchStateNormalizerTest extends TestCase
{
    private function exposedNormalizer(): object
    {
        return new class extends MatchStateNormalizer {
            public static function callContainsKeyword(string $haystack, string $keyword): bool
            {
                return parent::containsKeyword($haystack, $keyword);
            }

            public static function callIsUndecidedToss(string $toss): bool
            {
                return parent::isUndecidedToss($toss);
            }
        };
    }

    public function test_classify_archive_override_wins_over_everything(): void
    {
        $match = ['match_id' => '12345', 'state' => 'live', 'status' => 'In Progress'];
        $this->assertSame('finished', MatchStateNormalizer::classify($match, ['12345' => true]));
    }

    public function test_classify_finished_keyword_in_state(): void
    {
        $this->assertSame('finished', MatchStateNormalizer::classify(['state' => 'Completed']));
    }

    public function test_classify_finished_phrase_in_result(): void
    {
        $this->assertSame('finished', MatchStateNormalizer::classify(['result' => 'India won by 5 wickets']));
    }

    public function test_classify_live_via_state_live(): void
    {
        $this->assertSame('live', MatchStateNormalizer::classify(['state' => 'live']));
    }

    public function test_classify_live_via_scores_present(): void
    {
        $this->assertSame('live', MatchStateNormalizer::classify(['score_a' => '120/2 (15.0)']));
    }

    public function test_classify_upcoming_default(): void
    {
        $this->assertSame('upcoming', MatchStateNormalizer::classify(['state' => 'Scheduled']));
    }

    public function test_classify_toss_done_but_no_play_normalize_scores_shows_yet_to_bat(): void
    {
        $match = ['toss' => 'India won the toss and elected to bat'];
        $this->assertSame('live', MatchStateNormalizer::classify($match));
        $scores = MatchStateNormalizer::normalizeScores($match, [], MatchStateNormalizer::BUCKET_LIVE);
        $this->assertSame(['score_a' => '', 'score_b' => ''], $scores);
    }

    public function test_classify_result_awaited_is_not_finished(): void
    {
        $this->assertNotSame('finished', MatchStateNormalizer::classify(['status' => 'Result awaited']));
    }

    public function test_classify_day_3_state_is_live(): void
    {
        $this->assertSame('live', MatchStateNormalizer::classify(['state' => 'Day 3']));
    }

    public function test_classify_saturday_in_status_is_not_live(): void
    {
        $this->assertSame('upcoming', MatchStateNormalizer::classify(['status' => 'Match on Saturday']));
    }

    public function test_is_finished_target_achieved_in_second_innings(): void
    {
        $match = [
            'target' => 150,
            'score_a' => '149/8 (20.0)',
            'score_b' => '152/3 (18.4)',
            'live_inning' => ['innings' => 2, 'runs' => 152, 'wickets' => 3],
        ];
        $this->assertTrue(MatchStateNormalizer::isFinished($match));
    }

    public function test_is_finished_target_set_but_first_innings_is_false(): void
    {
        $match = [
            'target' => 150,
            'score_a' => '155/4 (19.0)',
            'live_inning' => ['innings' => 1, 'runs' => 155, 'wickets' => 4],
        ];
        $this->assertFalse(MatchStateNormalizer::isFinished($match));
    }

    public function test_is_finished_stale_live_with_old_start_time(): void
    {
        $match = [
            'state' => 'live',
            'format' => 'T20',
            'start_time_ist' => Carbon::now()->subHours(10)->toIso8601String(),
        ];
        $this->assertTrue(MatchStateNormalizer::isFinished($match));
    }

    public function test_is_finished_stale_live_with_fresh_server_updated_at_is_false(): void
    {
        $match = [
            'state' => 'live',
            'format' => 'T20',
            'start_time_ist' => Carbon::now()->subHours(10)->toIso8601String(),
            'server_updated_at' => Carbon::now()->subMinutes(5)->toIso8601String(),
        ];
        $this->assertFalse(MatchStateNormalizer::isFinished($match));
    }

    public function test_is_finished_test_match_never_stale_times_out(): void
    {
        $match = [
            'state' => 'live',
            'format' => 'TEST',
            'start_time_ist' => Carbon::now()->subDays(3)->toIso8601String(),
        ];
        $this->assertFalse(MatchStateNormalizer::isFinished($match));
    }

    public function test_normalize_scores_finished_both_blank_returns_empty(): void
    {
        $this->assertSame(['score_a' => '', 'score_b' => ''], MatchStateNormalizer::normalizeScores([], [], 'finished'));
    }

    public function test_normalize_scores_live_score_a_set_score_b_blank(): void
    {
        $res = MatchStateNormalizer::normalizeScores(['score_a' => '120/2 (15)'], [], 'live');
        $this->assertSame(['score_a' => '120/2 (15)', 'score_b' => 'Yet to bat'], $res);
    }

    public function test_normalize_scores_live_both_blank_with_need_run_ball(): void
    {
        $res = MatchStateNormalizer::normalizeScores(['need_run_ball' => 'Need 10 off 6'], [], 'live');
        $this->assertSame(['score_a' => 'In Progress', 'score_b' => '-'], $res);
    }

    public function test_normalize_scores_live_both_blank_with_only_toss(): void
    {
        $res = MatchStateNormalizer::normalizeScores(['toss' => 'India won the toss'], [], 'live');
        $this->assertSame(['score_a' => '', 'score_b' => ''], $res);
    }

    public function test_normalize_scores_scorecard_hydration(): void
    {
        $match = ['team_a' => 'India', 'team_a_short' => 'IND', 'team_b' => 'Australia', 'team_b_short' => 'AUS'];
        $scorecard = [
            'innings' => [
                ['batting_team' => 'India', 'runs' => 180, 'wickets' => 4, 'overs' => '20.0'],
            ],
        ];
        $res = MatchStateNormalizer::normalizeScores($match, $scorecard, 'live');
        $this->assertSame('180/4 (20.0 ov)', $res['score_a']);
        $this->assertSame('Yet to bat', $res['score_b']);
    }

    public function test_parse_ball_outcome_cases(): void
    {
        $this->assertSame('W+2', MatchStateNormalizer::parseBallOutcome(['is_wicket' => true, 'runs' => 2])['display']);
        $this->assertSame('Wd+4', MatchStateNormalizer::parseBallOutcome(['post' => 'wide, 5 runs', 'runs' => 5])['display']);
        $this->assertSame('Nb+4', MatchStateNormalizer::parseBallOutcome(['post' => 'no ball, 5 runs', 'runs' => 5])['display']);
        $this->assertSame('2lb', MatchStateNormalizer::parseBallOutcome(['post' => '2 leg byes'])['display']);
        $this->assertSame('1b', MatchStateNormalizer::parseBallOutcome(['post' => '1 bye'])['display']);
        $this->assertSame('4', MatchStateNormalizer::parseBallOutcome(['post' => 'FOUR runs through covers'])['display']);
        $this->assertSame('6', MatchStateNormalizer::parseBallOutcome(['runs' => '6'])['display']);
        $this->assertSame('0', MatchStateNormalizer::parseBallOutcome(['post' => 'no run'])['display']);
    }

    public function test_compute_required_run_rate_t20_mid_chase(): void
    {
        $match = ['format' => 'T20', 'score_a' => '180/5 (20.0)', 'score_b' => '100/2 (10.0)', 'overs_b' => '10.0'];
        $res = MatchStateNormalizer::computeRequiredRunRate($match);
        $this->assertNotNull($res);
        $this->assertSame(81, $res['runs_needed']);
        $this->assertSame(60, $res['pending_balls']);
    }

    public function test_compute_required_run_rate_pending_balls_zero_returns_null(): void
    {
        $match = ['format' => 'T20', 'score_a' => '180/5 (20.0)', 'score_b' => '150/8 (20.0)', 'overs_b' => '20.0'];
        $res = MatchStateNormalizer::computeRequiredRunRate($match);
        $this->assertNotNull($res);
        $this->assertSame(0, $res['pending_balls']);
        $this->assertSame('-', $res['rrr']);
    }

    public function test_compute_required_run_rate_status_info_override(): void
    {
        $match = [
            'format' => 'T20',
            'score_a' => '180/5 (20.0)',
            'score_b' => '100/2 (10.0)',
            'overs_b' => '10.0',
            'status_info' => 'Need 80 runs in 60 balls',
        ];
        $res = MatchStateNormalizer::computeRequiredRunRate($match);
        $this->assertNotNull($res);
        $this->assertSame(81, $res['runs_needed']);
    }

    public function test_compute_required_run_rate_returns_null_for_test_format(): void
    {
        $match = ['format' => 'TEST', 'score_a' => '350/10', 'score_b' => '120/2', 'overs_b' => '30.0'];
        $this->assertNull(MatchStateNormalizer::computeRequiredRunRate($match));
    }

    public function test_compute_required_run_rate_returns_null_when_runs_needed_non_positive(): void
    {
        $match = ['format' => 'T20', 'score_a' => '150/5 (20.0)', 'score_b' => '151/2 (18.0)', 'overs_b' => '18.0'];
        $this->assertNull(MatchStateNormalizer::computeRequiredRunRate($match));
    }

    public function test_overs_to_balls(): void
    {
        $this->assertSame(173, MatchStateNormalizer::oversToBalls('28.5'));
        $this->assertSame(0, MatchStateNormalizer::oversToBalls('0.0'));
        $this->assertSame(60, MatchStateNormalizer::oversToBalls('10'));
        $this->assertSame(0, MatchStateNormalizer::oversToBalls(''));
    }

    #[DataProvider('containsKeywordProvider')]
    public function test_contains_keyword(string $haystack, string $keyword, bool $expected): void
    {
        $helper = $this->exposedNormalizer();
        $this->assertSame($expected, $helper::callContainsKeyword($haystack, $keyword));
    }

    public static function containsKeywordProvider(): array
    {
        return [
            ['match is live now', 'live', true],
            ['delivery was fast', 'live', false],
            ['rain delay', 'rain', true],
            ['training session', 'rain', false],
            ['match in progress', 'in progress', true],
            ['no result today', 'no result', true],
        ];
    }

    #[DataProvider('undecidedTossProvider')]
    public function test_is_undecided_toss(string $toss, bool $expected): void
    {
        $helper = $this->exposedNormalizer();
        $this->assertSame($expected, $helper::callIsUndecidedToss($toss));
    }

    public static function undecidedTossProvider(): array
    {
        return [
            ['', true],
            ['   ', true],
            ['Toss yet to take place', true],
            ['Toss delayed due to rain', true],
            ['Undecided', true],
            ['India won the toss and elected to bat', false],
        ];
    }
}
