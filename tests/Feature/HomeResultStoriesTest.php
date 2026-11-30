<?php

namespace Tests\Feature;

use App\Livewire\Pages\HomeLiveScores;
use App\Models\CompletedMatchScorecard;
use App\Models\FinishedMatch;
use App\Models\ManagedMatch;
use App\Models\SkippedSeries;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use Tests\TestCase;

class HomeResultStoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_builds_last_24h_stories_with_strict_filtering_normalization_and_sorting(): void
    {
        $nowIst = Carbon::create(2026, 11, 30, 18, 0, 0, 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);

        SkippedSeries::create([
            'series_id' => 999,
            'series_name' => 'Skipped League 2026',
            'series_slug' => 'skipped-league-2026',
            'is_skipped' => true,
        ]);

        ManagedMatch::create([
            'match_id' => 5004,
            'series_name' => 'Covered Series',
            'is_covered' => false,
        ]);

        // Recent finished match in FinishedMatch (3h ago) with Scorecard POTM + valid toss
        $threeHoursAgoUtc = $nowIst->copy()->subHours(3)->setTimezone('UTC');
        FinishedMatch::create([
            'match_id' => '5001',
            'series_name' => 'India vs Australia T20I',
            'match_title' => '2nd T20I',
            'result_text' => 'India won by 24 runs',
            'score_a' => '184/6 (20.0)',
            'score_b' => '160/9 (20.0)',
            'match_data' => [
                'match_id' => 5001,
                'series_name' => 'India vs Australia T20I',
                'match_desc' => '2nd T20I',
                'team_a' => 'India',
                'team_b' => 'Australia',
                'team_a_short' => 'IND',
                'team_b_short' => 'AUS',
                'score_a' => '184/6 (20.0)',
                'score_b' => '160/9 (20.0)',
                'result' => 'India won by 24 runs',
                'toss' => 'India won the toss and elected to bat',
                'state' => 'Complete',
            ],
            'match_json' => [
                'match_id' => 5001,
            ],
            'fetched_at' => $threeHoursAgoUtc,
            'archived_at' => $threeHoursAgoUtc,
        ]);

        CompletedMatchScorecard::create([
            'match_id' => '5001',
            'series_name' => 'India vs Australia T20I',
            'match_title' => '2nd T20I',
            'result_text' => 'India won by 24 runs',
            'scorecard_payload' => [
                'potm' => 'Suryakumar Yadav',
                'innings' => [],
            ],
        ]);

        // Newer finished match (1h ago) with undecided toss, missing score_b ("Yet to bat"), and no POTM
        $oneHourAgoUtc = $nowIst->copy()->subHour()->setTimezone('UTC');
        FinishedMatch::create([
            'match_id' => '5002',
            'series_name' => 'SA20 2026',
            'match_title' => '15th Match',
            'result_text' => 'MI Cape Town won by 10 runs (DLS)',
            'match_data' => [
                'match_id' => 5002,
                'series_name' => 'SA20 2026',
                'match_desc' => '15th Match',
                'team_a' => 'MI Cape Town',
                'team_b' => 'Sunrisers Eastern Cape',
                'team_a_short' => 'MICT',
                'team_b_short' => 'SEC',
                'score_a' => '142/4 (15.0)',
                'score_b' => 'Yet to bat',
                'result' => 'MI Cape Town won by 10 runs (DLS)',
                'toss' => 'Toss yet to take place',
                'state' => 'Finished',
            ],
            'match_json' => [
                'match_id' => 5002,
            ],
            'fetched_at' => $oneHourAgoUtc,
            'archived_at' => $oneHourAgoUtc,
        ]);

        // Stale finished match (26h ago) -> EXCLUDE
        $staleUtc = $nowIst->copy()->subHours(26)->setTimezone('UTC');
        $staleMatch = FinishedMatch::create([
            'match_id' => '5003',
            'series_name' => 'Old Series',
            'match_title' => '1st ODI',
            'result_text' => 'England won by 5 wkts',
            'match_data' => [
                'match_id' => 5003,
                'series_name' => 'Old Series',
                'match_desc' => '1st ODI',
                'team_a' => 'England',
                'team_b' => 'New Zealand',
                'result' => 'England won by 5 wkts',
                'state' => 'Complete',
                'end_date' => $staleUtc->toIso8601String(),
            ],
            'match_json' => [
                'match_id' => 5003,
            ],
            'fetched_at' => $staleUtc,
            'archived_at' => $staleUtc,
        ]);
        $staleMatch->timestamps = false;
        $staleMatch->updated_at = $staleUtc;
        $staleMatch->created_at = $staleUtc;
        $staleMatch->save();

        // Feed candidates: skipped series, uncovered match, live match, and duplicate 5001
        $recentFeed = [
            [
                'match_id' => 5001,
                'series_name' => 'India vs Australia T20I',
                'team_a' => 'India',
                'team_b' => 'Australia',
                'state' => 'Complete',
                'result' => 'India won by 24 runs',
            ],
            [
                'match_id' => 5004,
                'series_name' => 'Covered Series',
                'team_a' => 'Team X',
                'team_b' => 'Team Y',
                'state' => 'Complete',
                'result' => 'Team X won by 2 wkts',
                'end_date' => $oneHourAgoUtc->toIso8601String(),
            ],
            [
                'match_id' => 5005,
                'series_id' => 999,
                'series_name' => 'Skipped League 2026',
                'team_a' => 'Alpha',
                'team_b' => 'Beta',
                'state' => 'Complete',
                'result' => 'Alpha won by 8 runs',
                'end_date' => $oneHourAgoUtc->toIso8601String(),
            ],
            [
                'match_id' => 5006,
                'series_name' => 'Live Cup',
                'team_a' => 'Pakistan',
                'team_b' => 'Sri Lanka',
                'state' => 'Live',
                'status' => 'In Progress',
                'score_a' => '110/2 (12.0)',
                'end_date' => $oneHourAgoUtc->toIso8601String(),
            ],
        ];

        $component = new HomeLiveScores();
        $stories = $component->buildLast24HoursResultStories($recentFeed);

        $this->assertCount(2, $stories);

        // Newest first: 5002 (1h ago) then 5001 (3h ago)
        $this->assertSame('5002', $stories[0]['match_id']);
        $this->assertSame('1h ago', $stories[0]['completed_ago']);
        $this->assertSame('-', $stories[0]['score_b']);
        $this->assertNull($stories[0]['toss_text']);
        $this->assertNull($stories[0]['man_of_the_match']);

        $this->assertSame('5001', $stories[1]['match_id']);
        $this->assertSame('3h ago', $stories[1]['completed_ago']);
        $this->assertSame('India', $stories[1]['winner_name']);
        $this->assertSame('India won the toss and elected to bat', $stories[1]['toss_text']);
        $this->assertSame('Suryakumar Yadav', $stories[1]['man_of_the_match']);
        $this->assertStringContainsString('/scorecard/', $stories[1]['detail_url']);
    }

    public function test_stories_strip_renders_only_when_non_empty(): void
    {
        $baseData = [
            'activeTab' => 'live',
            'liveCount' => 0,
            'upcomingCount' => 0,
            'finishedCount' => 0,
            'liveMatches' => [],
            'upcomingMatches' => [],
            'todayUpcomingMatches' => [],
            'finishedMatches' => [],
            'paginatedUpcomingMatches' => [],
            'paginatedFinishedMatches' => [],
            'upcomingPage' => 1,
            'upcomingTotalPages' => 1,
            'finishedPage' => 1,
            'finishedTotalPages' => 1,
            'perPage' => 10,
            'matches' => [],
            'featuredNews' => collect(),
            'recentNews' => collect(),
            'seoData' => ['title' => 'CricWire'],
            'captainAlertBattles' => collect(),
            'recentSquadBattles' => collect(),
        ];

        $emptyHtml = View::make('livewire.pages.home-live-scores', array_merge($baseData, [
            'recentResultStories' => [],
        ]))->render();

        $this->assertStringNotContainsString('Last 24h Results', $emptyHtml);
        $this->assertStringNotContainsString('recent-result-stories-strip', $emptyHtml);

        $populatedHtml = View::make('livewire.pages.home-live-scores', array_merge($baseData, [
            'recentResultStories' => [
                [
                    'match_id' => '5001',
                    'series_name' => 'India vs Australia T20I',
                    'match_desc' => '2nd T20I',
                    'team_a' => 'India',
                    'team_a_short' => 'IND',
                    'team_a_flag' => null,
                    'team_b' => 'Australia',
                    'team_b_short' => 'AUS',
                    'team_b_flag' => null,
                    'score_a' => '184/6 (20.0)',
                    'score_b' => '160/9 (20.0)',
                    'winner_name' => 'India',
                    'result_text' => 'India won by 24 runs',
                    'toss_text' => 'India won the toss and elected to bat',
                    'man_of_the_match' => 'Suryakumar Yadav',
                    'detail_url' => 'http://localhost/match-detail/india-vs-australia/scorecard/india-vs-australia-2nd-t20i-5001',
                    'completed_ago' => '3h ago',
                ],
            ],
        ]))->render();

        $this->assertStringContainsString('Last 24h Results', $populatedHtml);
        $this->assertStringContainsString('1 Result', $populatedHtml);
        $this->assertStringContainsString('Suryakumar Yadav', $populatedHtml);
        $this->assertStringContainsString('cricwire_seen_result_stories', $populatedHtml);
        $this->assertStringContainsString('Scorecard →', $populatedHtml);
    }

    public function test_homepage_livewire_renders_successfully_with_zero_24h_stories(): void
    {
        Livewire::test(HomeLiveScores::class)
            ->assertStatus(200)
            ->assertDontSee('Last 24h Results');
    }
}
