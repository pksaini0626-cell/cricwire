<?php

namespace Tests\Unit;

use App\Services\Cricket\MatchStateNormalizer;
use PHPUnit\Framework\TestCase;

class MatchDetailFixesTest extends TestCase
{
    public function test_parse_ball_outcome_handles_all_delivery_types(): void
    {
        $cases = [
            [['runs' => '0', 'post' => 'Ali to Jonty, no run'], '0', 'dot'],
            [['runs' => '1', 'post' => 'Awais to Zak, 1 run'], '1', 'run'],
            [['runs' => '2', 'post' => 'Awais to Zak, 2 runs'], '2', 'run'],
            [['runs' => '4', 'post' => 'Ali to Jonty, FOUR'], '4', 'four'],
            [['runs' => '6', 'post' => 'Ali to Jonty, SIX'], '6', 'six'],
            [['runs' => '0', 'post' => 'Ali to Jonty, out Caught'], 'W', 'wicket'],
            [['runs' => '1', 'post' => 'Ali to Jonty, wide'], 'Wd', 'wide'],
            [['runs' => '2', 'post' => 'Ali to Jonty, wide, 1 run'], 'Wd+1', 'wide'],
            [['runs' => '1', 'post' => 'Ali to Jonty, no ball'], 'Nb', 'noball'],
            [['runs' => '5', 'post' => 'Ali to Jonty, no ball, FOUR'], 'Nb+4', 'noball'],
            [['runs' => '1', 'post' => 'Ali to Jonty, 1 leg bye'], '1lb', 'legbye'],
        ];

        foreach ($cases as [$comment, $expectedDisplay, $expectedType]) {
            $res = MatchStateNormalizer::parseBallOutcome($comment);
            $this->assertSame($expectedDisplay, $res['display'], json_encode($comment));
            $this->assertSame($expectedType, $res['type'], json_encode($comment));
        }
    }

    public function test_compute_win_modal_row(): void
    {
        $row = MatchStateNormalizer::computeWinModalRow(1.84, 2.05, 'IND', 'AUS');
        $this->assertSame(['team' => 'IND', 'min_rate' => 84, 'max_rate' => 86], $row);

        $this->assertNull(MatchStateNormalizer::computeWinModalRow(2.00, 2.10, 'IND', 'AUS'));
        $this->assertNull(MatchStateNormalizer::computeWinModalRow(null, 1.80, 'IND', 'AUS'));
    }

    public function test_compute_projected_score_odi_first_innings(): void
    {
        $proj = MatchStateNormalizer::computeProjectedScore(58, '22.2', 'ODI', false, false);
        $this->assertNotNull($proj);
        $this->assertSame(50, $proj['total_overs']);
        $this->assertSame('2.60', $proj['crr']);
        $this->assertCount(4, $proj['columns']);
        $this->assertTrue($proj['columns'][0]['is_crr']);
        $this->assertIsInt($proj['columns'][0]['projected']);
        $this->assertSame('2.00', $proj['columns'][1]['rate_label']);
        $this->assertSame('3.00', $proj['columns'][2]['rate_label']);
        $this->assertSame('4.00', $proj['columns'][3]['rate_label']);

        // Hidden for 2nd innings, Test, or Finished
        $this->assertNull(MatchStateNormalizer::computeProjectedScore(58, '22.2', 'ODI', true, false));
        $this->assertNull(MatchStateNormalizer::computeProjectedScore(58, '22.2', 'Test', false, false));
        $this->assertNull(MatchStateNormalizer::computeProjectedScore(58, '22.2', 'ODI', false, true));
    }

    public function test_compute_key_stats(): void
    {
        $match = ['current_runs' => 58, 'current_overs' => '22.2'];
        $scorecard = [
            'innings' => [
                [
                    'runs' => 58,
                    'overs' => '22.2',
                    'batting' => [
                        ['name' => 'Jonty Jenner', 'runs' => 0, 'balls' => 11],
                    ],
                    'fall_of_wickets' => [
                        ['balwer' => 'Jonty Jenner', 'batsman' => 'lbw b Awais Ali Shah', 'score' => '58/4', 'over' => '22.2'],
                    ],
                ],
            ],
        ];
        $liveBatters = [
            ['name' => 'Zak Tribe', 'runs' => 5, 'balls' => 15],
        ];
        $stats = MatchStateNormalizer::computeKeyStats($match, $scorecard, $liveBatters, 'United Arab Emirates opt to bowl', null);
        $this->assertSame('0 (0)', $stats['partnership']);
        $this->assertSame('Zak Tribe 5(15)', $stats['partnership_batters']);
        $this->assertSame('Jonty Jenner lbw b Awais Ali Shah 0(11) - 58/4 in 22.2 ov', $stats['last_wicket']);
        $this->assertSame('United Arab Emirates opt to bowl', $stats['toss']);
    }
}
