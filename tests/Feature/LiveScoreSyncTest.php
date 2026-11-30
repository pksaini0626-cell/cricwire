<?php

namespace Tests\Feature;

use App\Http\Controllers\Cricket\LiveMatchController;
use App\Services\Cricket\CricketLiveApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LiveScoreSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_build_live_match_payload_prefers_fresh_miniscore_even_with_mismatched_short_codes_and_preserves_live_bowler(): void
    {
        $service = new CricketLiveApiService();

        $baseMatch = [
            'match_id' => 9001,
            'team_a' => 'Sunrisers Hyderabad',
            'team_a_short' => 'SH', // generateTeamShort produces SH, while API miniscore uses SRH
            'team_b' => 'Punjab Kings',
            'team_b_short' => 'PK', // generateTeamShort produces PK, while API miniscore uses PBKS
            'format' => 'T20',
            'state' => 'Live',
            'score_a' => '182/5 (20 ov)',
            'score_b' => '110/2 (11.4 ov)',
            'team_b_over' => '11.4',
            'score' => '110/2 (11.4 ov)',
            'need_run_ball' => 'PBKS need 73 runs in 50 balls',
        ];

        $commRes = [
            'commentary' => [
                [
                    'over' => 11,
                    'ball' => 5,
                    'runs' => 6,
                    'type' => 'six',
                    'text' => 'SIX! Launches it over long-on!',
                    'batsman' => 'Shashank Singh',
                    'bowler' => 'Pat Cummins',
                ],
            ],
            'miniscore' => [
                'innings_scores' => [
                    ['bat_team' => 'SRH', 'score' => 182, 'wickets' => 5, 'overs' => '20'],
                    ['bat_team' => 'PBKS', 'score' => 116, 'wickets' => 2, 'overs' => '11.5'],
                ],
                'striker' => [
                    'name' => 'Shashank Singh',
                    'runs' => 42,
                    'balls' => 20,
                    'fours' => 3,
                    'sixes' => 3,
                    'strike_rate' => '210.00',
                ],
                'non_striker' => [
                    'name' => 'Prabhsimran Singh',
                    'runs' => 51,
                    'balls' => 32,
                    'fours' => 6,
                    'sixes' => 1,
                    'strike_rate' => '159.38',
                ],
                'bowler_striker' => [
                    'name' => 'Pat Cummins',
                    'overs' => '2.5',
                    'maidens' => 0,
                    'runs' => 28,
                    'wickets' => 1,
                    'economy' => '9.88',
                ],
                'status' => 'PBKS need 67 runs in 49 balls',
            ],
        ];

        // Stale scorecard from 16s ago (still at 11.4 ov, 110/2, bowler at 2.4 ov, 22 runs)
        $scorecardRes = [
            'innings' => [
                [
                    'bat_team' => 'Sunrisers Hyderabad',
                    'score' => '182/5 (20 ov)',
                ],
                [
                    'bat_team' => 'Punjab Kings',
                    'score' => '110/2 (11.4 ov)',
                    'bowlers' => [
                        ['name' => 'Bhuvneshwar Kumar', 'overs' => '3.0', 'maidens' => 0, 'runs' => 24, 'wickets' => 1, 'economy' => '8.00'],
                        ['name' => 'Pat Cummins', 'overs' => '2.4', 'maidens' => 0, 'runs' => 22, 'wickets' => 1, 'economy' => '8.25'],
                    ],
                ],
            ],
        ];

        $payload = $service->buildLiveMatchPayload(9001, $baseMatch, $commRes, $scorecardRes);

        $this->assertSame('182/5 (20 ov)', $payload['score_a']);
        $this->assertSame('116/2 (11.5 ov)', $payload['score_b']);
        $this->assertSame('116/2 (11.5 ov)', $payload['score']);
        $this->assertSame('11.5', $payload['team_b_over']);
        $this->assertSame('PBKS need 67 runs in 49 balls', $payload['need_run_ball']);
        $this->assertSame(67, $payload['run_needed']);
        $this->assertSame(49, $payload['balls_rem']);

        // Fresh miniscore bowler must not be overwritten by stale scorecard bowler
        $this->assertSame('Pat Cummins', $payload['live_bowler']['name']);
        $this->assertSame('2.5', $payload['live_bowler']['overs']);
        $this->assertSame(28, $payload['live_bowler']['runs']);
        // Previous bowler from scorecard should be appended as second entry
        $this->assertCount(2, $payload['live_bowlers']);
        $this->assertSame('Bhuvneshwar Kumar', $payload['live_bowlers'][1]['name']);
    }

    public function test_build_live_match_payload_preserves_multi_innings_test_scores(): void
    {
        $service = new CricketLiveApiService();

        $baseMatch = [
            'match_id' => 9002,
            'team_a' => 'India',
            'team_a_short' => 'IND',
            'team_b' => 'Australia',
            'team_b_short' => 'AUS',
            'format' => 'Test',
            'state' => 'Live',
        ];

        $commRes = [
            'commentary' => [],
            'miniscore' => [
                'innings_scores' => [
                    ['bat_team' => 'IND', 'score' => 320, 'wickets' => 10, 'overs' => '95.2'],
                    ['bat_team' => 'AUS', 'score' => 290, 'wickets' => 10, 'overs' => '88.0'],
                    ['bat_team' => 'IND', 'score' => 145, 'wickets' => 3, 'overs' => '41.4'],
                ],
            ],
        ];

        $payload = $service->buildLiveMatchPayload(9002, $baseMatch, $commRes, ['innings' => []]);

        $this->assertSame('320/10 (95.2 ov) & 145/3 (41.4 ov)', $payload['score_a']);
        $this->assertSame('290/10 (88.0 ov)', $payload['score_b']);
    }

    public function test_get_fast_match_data_syncs_miniscore_when_fetching_commentary_on_cached_payload(): void
    {
        Cache::put('cricket:redis:match:9003', [
            'match_id' => 9003,
            'id' => 9003,
            'team_a' => 'India',
            'team_a_short' => 'IND',
            'team_b' => 'England',
            'team_b_short' => 'ENG',
            'format' => 'T20',
            'state' => 'Live',
            'score_a' => '54/1 (6.1 ov)',
            'team_a_scores' => '54/1 (6.1 ov)',
            'team_a_over' => '6.1',
            'score_b' => '',
            'commentary' => [],
            'recent_balls' => [],
            'server_updated_at' => now()->subSeconds(3)->toIso8601String(),
            'updated_at' => now()->subSeconds(3)->toIso8601String(),
        ], 10);

        Http::fake([
            '*/cricket/commentary/9003' => Http::response([
                'data' => [
                    'commentary' => [
                        [
                            'over' => 6,
                            'ball' => 2,
                            'runs' => 4,
                            'type' => 'four',
                            'text' => 'FOUR! Driven crisply through covers.',
                            'batsman' => 'Virat Kohli',
                            'bowler' => 'Jofra Archer',
                        ],
                    ],
                    'miniscore' => [
                        'innings_scores' => [
                            ['bat_team' => 'IND', 'score' => 58, 'wickets' => 1, 'overs' => '6.2'],
                        ],
                        'striker' => ['name' => 'Virat Kohli', 'runs' => 26, 'balls' => 15, 'fours' => 4, 'sixes' => 0, 'strike_rate' => '173.33'],
                        'bowler_striker' => ['name' => 'Jofra Archer', 'overs' => '1.2', 'maidens' => 0, 'runs' => 14, 'wickets' => 0, 'economy' => '10.50'],
                        'status' => 'India batting',
                    ],
                ],
            ], 200),
        ]);

        $service = new CricketLiveApiService();
        $data = $service->getFastMatchData(9003, true);

        $this->assertSame('58/1 (6.2 ov)', $data['score_a']);
        $this->assertSame('6.2', $data['team_a_over']);
        $this->assertNotEmpty($data['commentary']);
        $this->assertSame('four', $data['recent_balls'][0]['event_type']);
        $this->assertSame('Virat Kohli', $data['batters'][0]['name']);
        $this->assertSame('Jofra Archer', $data['live_bowler']['name']);
    }

    public function test_get_fast_match_data_transitions_stale_upcoming_cache_to_live_without_waiting_two_minutes(): void
    {
        // Cached as upcoming 25 seconds ago
        Cache::put('cricket:redis:match:9004', [
            'match_id' => 9004,
            'id' => 9004,
            'team_a' => 'Australia',
            'team_a_short' => 'AUS',
            'team_b' => 'New Zealand',
            'team_b_short' => 'NZ',
            'format' => 'T20',
            'state' => 'Scheduled',
            'status' => 'Scheduled',
            'server_updated_at' => now()->subSeconds(25)->toIso8601String(),
            'updated_at' => now()->subSeconds(25)->toIso8601String(),
        ], 120);

        Cache::put('cricket:redis:fast_home_data', [
            'live' => [
                [
                    'match_id' => 9004,
                    'id' => 9004,
                    'team_a' => 'Australia',
                    'team_a_short' => 'AUS',
                    'team_b' => 'New Zealand',
                    'team_b_short' => 'NZ',
                    'format' => 'T20',
                    'state' => 'Live',
                    'status' => 'In Progress',
                    'score_a' => '12/0 (1.1 ov)',
                    'team_a_scores' => '12/0 (1.1 ov)',
                ],
            ],
            'upcoming' => [],
            'recent' => [],
        ], 10);

        Http::fake([
            '*/cricket/commentary/9004' => Http::response([
                'data' => [
                    'commentary' => [
                        ['over' => 1, 'ball' => 2, 'runs' => 1, 'type' => 'ball', 'text' => '1 run', 'batsman' => 'Head', 'bowler' => 'Boult'],
                    ],
                    'miniscore' => [
                        'innings_scores' => [
                            ['bat_team' => 'AUS', 'score' => 13, 'wickets' => 0, 'overs' => '1.2'],
                        ],
                    ],
                ],
            ], 200),
            '*/cricket/scorecard/9004' => Http::response(['data' => ['innings' => []]], 200),
            '*/cricket/match-facts/9004' => Http::response(['data' => []], 200),
        ]);

        $service = new CricketLiveApiService();
        $data = $service->getFastMatchData(9004, true);

        $this->assertSame('Live', $data['state']);
        $this->assertSame('13/0 (1.2 ov)', $data['score_a']);
    }

    public function test_live_match_controller_hydrates_fresher_detail_scores_onto_home_live_list(): void
    {
        Cache::put('cricket:redis:home', [
            'live' => [
                [
                    'match_id' => 9005,
                    'id' => 9005,
                    'team_a' => 'India',
                    'team_a_short' => 'IND',
                    'team_b' => 'Australia',
                    'team_b_short' => 'AUS',
                    'format' => 'ODI',
                    'state' => 'Live',
                    'status' => 'In Progress',
                    'score_a' => '140/2 (25.1 ov)',
                    'team_a_scores' => '140/2 (25.1 ov)',
                ],
            ],
            'upcoming' => [],
            'recent' => [],
        ], 3600);

        Cache::put('cricket:live_match_payload:9005', [
            'match_id' => 9005,
            'score_a' => '146/2 (25.3 ov)',
            'team_a_scores' => '146/2 (25.3 ov)',
            'team_a_over' => '25.3',
            'status' => 'India 146/2',
        ], 10);

        $controller = app(LiveMatchController::class);
        $liveList = $controller->getLiveMatches();

        $this->assertCount(1, $liveList);
        $this->assertSame('146/2', $liveList[0]['score_a']);
        $this->assertSame('25.3', $liveList[0]['team_a_over']);
    }
}
