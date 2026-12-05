<?php

namespace Tests\Unit;

use App\Helpers\CricketSlugHelper;
use App\Helpers\SystemSetting;
use App\Livewire\Pages\HomeLiveScores;
use App\Livewire\Pages\MatchDetail;
use App\Services\Cricket\ApiCricketService;
use App\Services\Cricket\MatchStateNormalizer;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class Section14CricketSpecTest extends TestCase
{
    public function test_01_canonical_light_and_full_mode_and_test_score_split(): void
    {
        $service = new ApiCricketService();
        $raw = [
            'event_key' => '12345',
            'league_name' => 'Test Series',
            'league_key' => '99',
            'event_type' => 'Test',
            'event_home_team' => 'South Africa',
            'event_away_team' => 'New Zealand',
            'event_home_final_result' => '320/8 & 145/2',
            'event_away_final_result' => '280/10',
            'event_status' => 'Live',
            'event_live' => '1',
            'comments' => [],
        ];

        $light = $service->normalizeEvent($raw, 'light');
        $this->assertSame('light', $light['mode']);
        $this->assertArrayNotHasKey('scorecard', $light);
        $this->assertArrayNotHasKey('series', $light);
        $this->assertArrayNotHasKey('matchs', $light);
        $this->assertSame(['320/8', '145/2'], $light['score_a_innings']);
        $this->assertSame(['280/10'], $light['score_b_innings']);

        $full = $service->normalizeEvent($raw, 'full');
        $this->assertSame('full', $full['mode']);
        $this->assertArrayHasKey('scorecard', $full);
        $this->assertArrayHasKey('commentary', $full);
        $this->assertArrayHasKey('recent_balls', $full);
        $this->assertArrayHasKey('playing_xi', $full);
    }

    public function test_02_status_machine_stumps_is_always_live(): void
    {
        $this->assertSame('Live-Stumps', MatchStateNormalizer::classifyApiCricketStatus([
            'event_status' => 'Stumps - Day 2',
            'event_live' => '0',
        ]));
        $this->assertTrue(MatchStateNormalizer::isLiveStatus('Live-Stumps'));

        $this->assertSame('Live-Interval', MatchStateNormalizer::classifyApiCricketStatus([
            'event_status' => 'Innings Break',
            'event_live' => '1',
        ]));
        $this->assertSame('Live-Rain', MatchStateNormalizer::classifyApiCricketStatus([
            'event_status' => 'Rain Delay',
            'event_live' => '1',
        ]));
        $this->assertSame('Finished', MatchStateNormalizer::classifyApiCricketStatus([
            'event_status' => 'Finished',
            'event_live' => '0',
        ]));
        $this->assertSame('Live', MatchStateNormalizer::classifyApiCricketStatus([
            'event_status' => 'In Progress',
            'event_live' => '1',
        ]));
        $this->assertSame('Upcoming', MatchStateNormalizer::classifyApiCricketStatus([
            'event_status' => '',
            'event_live' => '0',
        ]));
    }

    public function test_03_short_code_first_letter_of_each_word(): void
    {
        $service = new ApiCricketService();
        $light = $service->normalizeEvent([
            'event_key' => '1',
            'event_home_team' => 'South Africa',
            'event_away_team' => 'Royal Challengers Bengaluru',
        ], 'light');

        $this->assertSame('SA', $light['team_a_short']);
        $this->assertSame('RCB', $light['team_b_short']);
    }

    public function test_04_slug_uses_str_slug(): void
    {
        $this->assertSame('indian-premier-league-2026', CricketSlugHelper::makeSeriesSlug('Indian Premier League 2026'));
        $slug = CricketSlugHelper::makeMatchSlug([
            'team_a' => 'India',
            'team_b' => 'Australia',
            'match_desc' => '1st Test',
        ], 98765);
        $this->assertSame('india-vs-australia-1st-test-98765', $slug);
    }

    public function test_05_system_setting_never_throws(): void
    {
        $result = SystemSetting::isMarketRatesEnabled();
        $this->assertIsBool($result);
    }

    public function test_06_no_retry_on_500_from_api_cricket(): void
    {
        config(['services.cricketapi.key' => 'test-key']);
        Http::fake([
            '*' => Http::response(['error' => 'Server Error'], 500),
        ]);

        $service = new ApiCricketService();
        $res = $service->getLiveScores(true);

        $this->assertSame([], $res);
        Http::assertSentCount(1);
    }

    public function test_07_homepage_tabs_include_recent(): void
    {
        $component = new HomeLiveScores();
        $component->setTab('recent');
        $this->assertSame('finished', $component->activeTab);
        $component->setTab('upcoming');
        $this->assertSame('upcoming', $component->activeTab);
        $component->setTab('live');
        $this->assertSame('live', $component->activeTab);
    }

    public function test_08_match_detail_supports_six_tabs_and_50_commentary_limit(): void
    {
        $component = new MatchDetail();
        $this->assertSame(50, $component->commentaryLimit);

        foreach (['commentary', 'scorecard', 'squad', 'odds', 'info', 'pointstable'] as $tab) {
            $component->setTab($tab);
            $this->assertSame($tab, $component->tab);
        }
    }

    public function test_09_recent_balls_capped_at_24(): void
    {
        $comments = ['Live' => []];
        for ($over = 0; $over < 5; $over++) {
            for ($ball = 1; $ball <= 6; $ball++) {
                $comments['Live'][] = [
                    'overs' => "{$over}.{$ball}",
                    'balls' => (string) $ball,
                    'runs' => '1',
                    'post' => "Ball {$over}.{$ball}",
                ];
            }
        }

        $service = new ApiCricketService();
        $full = $service->normalizeEvent([
            'event_key' => '555',
            'event_home_team' => 'India',
            'event_away_team' => 'England',
            'comments' => $comments,
        ], 'full');

        $this->assertCount(24, $full['recent_balls']);
    }

    public function test_10_invalidate_cache_does_not_throw(): void
    {
        $service = new ApiCricketService();
        $service->invalidateCache('12345');
        $this->assertTrue(true);
    }

    public function test_11_test_score_single_innings_split(): void
    {
        $service = new ApiCricketService();
        $light = $service->normalizeEvent([
            'event_key' => '777',
            'event_home_team' => 'India',
            'event_away_team' => 'Australia',
            'event_home_final_result' => '450/9d',
            'event_away_final_result' => '',
        ], 'light');

        $this->assertSame(['450/9d'], $light['score_a_innings']);
        $this->assertSame([], $light['score_b_innings']);
    }

    public function test_12_single_word_short_code(): void
    {
        $service = new ApiCricketService();
        $light = $service->normalizeEvent([
            'event_key' => '888',
            'event_home_team' => 'India',
            'event_away_team' => 'Pakistan',
        ], 'light');

        $this->assertSame('IND', $light['team_a_short']);
        $this->assertSame('PAK', $light['team_b_short']);
    }
}
