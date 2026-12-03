<?php

namespace App\Services\News;

use App\Models\CompletedMatchScorecard;
use App\Models\FinishedMatch;
use App\Models\NewsArticle;
use App\Models\Series;
use App\Services\Cricket\RapidApiCricketService;
use Carbon\Carbon;
use Illuminate\Support\Str;

class MatchReportGeneratorService
{
    public function __construct(
        protected RapidApiCricketService $cricketService,
        protected MatchReportBannerService $bannerService,
    ) {}

    /**
     * Generate a draft NewsArticle (with auto-generated 1200x630 banner) for a finished match.
     * If a report already exists for this match_id, returns the existing article instead.
     */
    public function generateDraftForMatch(FinishedMatch $finishedMatch, ?int $authorId = null): NewsArticle
    {
        $matchId = (string) $finishedMatch->match_id;

        $existing = NewsArticle::where('external_match_id', $matchId)->first();
        if ($existing) {
            return $existing;
        }

        $matchData = $finishedMatch->match_data ?? $finishedMatch->match_json ?? [];

        // Fetch cached info/scorecard/playingXI first; allow upstream only if cache is empty
        $infoPayload = $this->cricketService->getMatchInfo($matchId, false);
        if (empty($infoPayload['data'] ?? $infoPayload)) {
            $infoPayload = $this->cricketService->getMatchInfo($matchId, true);
        }
        $info = $infoPayload['data'] ?? $infoPayload;

        $scorecardRecord = CompletedMatchScorecard::where('match_id', $matchId)->first();
        $scorecardPayload = $scorecardRecord?->scorecard_payload;
        if (empty($scorecardPayload)) {
            $scorecardPayload = $this->cricketService->getMatchScorecard($matchId, false);
            if (empty($scorecardPayload['data'] ?? $scorecardPayload)) {
                $scorecardPayload = $this->cricketService->getMatchScorecard($matchId, true);
            }
        }
        $scorecard = $scorecardPayload['data'] ?? $scorecardPayload;

        $xiPayload = $this->cricketService->getMatchPlayingXI($matchId, false);
        if (empty($xiPayload['data'] ?? $xiPayload)) {
            $xiPayload = $this->cricketService->getMatchPlayingXI($matchId, true);
        }
        $playingXi = $xiPayload['data'] ?? $xiPayload;

        // Core match metadata
        $teamAName = $this->firstNonEmpty([
            $info['team_a'] ?? null,
            $matchData['team_a'] ?? null,
            $this->splitTeams($finishedMatch->match_title)[0] ?? null,
        ], 'Team A');

        $teamBName = $this->firstNonEmpty([
            $info['team_b'] ?? null,
            $matchData['team_b'] ?? null,
            $this->splitTeams($finishedMatch->match_title)[1] ?? null,
        ], 'Team B');

        $teamAShort = $this->firstNonEmpty([
            $info['team_a_short'] ?? null,
            $matchData['team_a_short'] ?? null,
        ], Str::upper(Str::substr($teamAName, 0, 3)));

        $teamBShort = $this->firstNonEmpty([
            $info['team_b_short'] ?? null,
            $matchData['team_b_short'] ?? null,
        ], Str::upper(Str::substr($teamBName, 0, 3)));

        $teamAScore = $this->firstNonEmpty([
            $finishedMatch->score_a,
            $info['team_a_scores'] ?? null,
            $matchData['team_a_scores'] ?? null,
        ], '');

        $teamBScore = $this->firstNonEmpty([
            $finishedMatch->score_b,
            $info['team_b_scores'] ?? null,
            $matchData['team_b_scores'] ?? null,
        ], '');

        $seriesName = $this->firstNonEmpty([
            $finishedMatch->series_name,
            $info['series'] ?? null,
            $matchData['series'] ?? null,
        ], 'Cricket Match');

        $matchNumber = $this->firstNonEmpty([
            $info['matchs'] ?? null,
            $matchData['matchs'] ?? null,
            $info['match_number'] ?? null,
        ], '');

        $resultText = $this->firstNonEmpty([
            $finishedMatch->result_text,
            $info['result'] ?? null,
            $matchData['result'] ?? null,
        ], 'Match Completed');

        $potm = $this->firstNonEmpty([
            $info['man_of_the_match'] ?? null,
            $info['potm'] ?? null,
            $scorecard['man_of_the_match'] ?? null,
            $matchData['man_of_the_match'] ?? null,
        ], '');

        $venue = $this->firstNonEmpty([
            $info['venue'] ?? null,
            $matchData['venue'] ?? null,
        ], '');

        $toss = $this->firstNonEmpty([
            $info['toss'] ?? null,
            $matchData['toss'] ?? null,
        ], '');

        $pitchReport = $this->firstNonEmpty([
            $info['pitch_report'] ?? null,
            $info['pitch'] ?? null,
            $matchData['pitch_report'] ?? null,
        ], '');

        $dateIst = $finishedMatch->fetched_at
            ? Carbon::parse($finishedMatch->fetched_at)->timezone('Asia/Kolkata')->format('d M Y, h:i A \I\S\T')
            : Carbon::now('Asia/Kolkata')->format('d M Y, h:i A \I\S\T');

        // Match Series in DB if available
        $matchedSeries = Series::where('name', $seriesName)
            ->orWhere('name', 'like', '%' . Str::limit($seriesName, 30, '') . '%')
            ->first();

        // Generate 1200x630 Banner
        $bannerPath = $this->bannerService->generate([
            'match_id' => $matchId,
            'series_name' => $seriesName,
            'match_number' => $matchNumber,
            'team_a_name' => $teamAName,
            'team_a_short' => $teamAShort,
            'team_a_score' => $teamAScore,
            'team_b_name' => $teamBName,
            'team_b_short' => $teamBShort,
            'team_b_score' => $teamBScore,
            'result_text' => $resultText,
            'potm' => $potm,
        ]);

        // Build Rich HTML Content
        $content = $this->buildHtmlReport([
            'match_id' => $matchId,
            'team_a_name' => $teamAName,
            'team_b_name' => $teamBName,
            'team_a_score' => $teamAScore,
            'team_b_score' => $teamBScore,
            'series_name' => $seriesName,
            'series_slug' => $matchedSeries?->slug,
            'match_number' => $matchNumber,
            'date_ist' => $dateIst,
            'result_text' => $resultText,
            'venue' => $venue,
            'toss' => $toss,
            'pitch_report' => $pitchReport,
            'potm' => $potm,
            'scorecard' => $scorecard,
            'playing_xi' => $playingXi,
        ]);

        $titlePrefix = $matchNumber ? "{$teamAName} vs {$teamBName}, {$matchNumber}" : "{$teamAName} vs {$teamBName}";
        $title = "{$titlePrefix} Match Report: {$resultText}";
        $slug = $this->uniqueSlug("{$teamAName}-vs-{$teamBName}-{$matchNumber}-match-report-{$matchId}");

        $summary = "{$titlePrefix} ({$seriesName}) — {$resultText}. Full scorecard, batting & bowling stats, playing XI, and match highlights on Cricwire.";

        return NewsArticle::create([
            'author_id' => $authorId,
            'external_match_id' => $matchId,
            'series_id' => $matchedSeries?->id,
            'series_slug' => $matchedSeries?->slug,
            'series_name' => $seriesName,
            'title' => Str::limit($title, 250, ''),
            'slug' => $slug,
            'category' => 'news',
            'featured_image' => $bannerPath,
            'summary' => Str::limit($summary, 300, ''),
            'content' => $content,
            'status' => 'draft',
            'is_published' => false,
            'seo_meta_title' => Str::limit("{$titlePrefix} | {$resultText} | Cricwire", 70, ''),
            'seo_meta_description' => Str::limit($summary, 160, ''),
        ]);
    }

    private function buildHtmlReport(array $d): string
    {
        $html = '';

        // Match Header
        $html .= '<h2>' . e($d['team_a_name']) . ' vs ' . e($d['team_b_name']);
        if ($d['match_number'] !== '') {
            $html .= ' — ' . e($d['match_number']);
        }
        $html .= '</h2>';

        $html .= '<p><strong>Series:</strong> ' . e($d['series_name']) . '<br>';
        $html .= '<strong>Date:</strong> ' . e($d['date_ist']) . '<br>';
        $html .= '<strong>Result:</strong> ' . e($d['result_text']);
        if ($d['potm'] !== '') {
            $html .= '<br><strong>Player of the Match:</strong> ' . e($d['potm']);
        }
        $html .= '</p>';

        // Venue & Toss
        if ($d['venue'] !== '' || $d['toss'] !== '') {
            $html .= '<h3>Match Details</h3><ul>';
            if ($d['venue'] !== '') {
                $html .= '<li><strong>Venue:</strong> ' . e($d['venue']) . '</li>';
            }
            if ($d['toss'] !== '') {
                $html .= '<li><strong>Toss:</strong> ' . e($d['toss']) . '</li>';
            }
            $html .= '</ul>';
        }

        // Conditional Pitch Report (ONLY if real data exists)
        if ($d['pitch_report'] !== '') {
            $html .= '<h3>Pitch Report</h3>';
            $html .= '<p>' . e($d['pitch_report']) . '</p>';
        }

        // Innings Summary
        if ($d['team_a_score'] !== '' || $d['team_b_score'] !== '') {
            $html .= '<h3>Innings Summary</h3><ul>';
            if ($d['team_a_score'] !== '') {
                $html .= '<li><strong>' . e($d['team_a_name']) . ':</strong> ' . e($d['team_a_score']) . '</li>';
            }
            if ($d['team_b_score'] !== '') {
                $html .= '<li><strong>' . e($d['team_b_name']) . ':</strong> ' . e($d['team_b_score']) . '</li>';
            }
            $html .= '</ul>';
        }

        // Scorecard Tables (Batting & Bowling)
        $inningsList = $this->extractInnings($d['scorecard']);
        foreach ($inningsList as $idx => $inning) {
            $inningTitle = $inning['name'] ?? ('Innings ' . ($idx + 1));
            $html .= '<h3>' . e($inningTitle) . '</h3>';

            if (!empty($inning['batsman'])) {
                $html .= $this->buildBattingTable($inning['batsman']);
            }
            if (!empty($inning['bolwer'] ?? $inning['bowler'] ?? [])) {
                $html .= $this->buildBowlingTable($inning['bolwer'] ?? $inning['bowler']);
            }
        }

        // Playing XI
        $xiHtml = $this->buildPlayingXiSection($d['playing_xi'], $d['team_a_name'], $d['team_b_name']);
        if ($xiHtml !== '') {
            $html .= $xiHtml;
        }

        // Internal Links
        $scorecardUrl = url('/live-cricket-score/' . $d['match_id'] . '/scorecard');
        $seriesUrl = url('/cricket-series');
        $html .= '<p><strong>Full Match Coverage:</strong> <a href="' . e($scorecardUrl) . '">View Full Scorecard &amp; Ball-by-Ball Commentary</a> | <a href="' . e($seriesUrl) . '">Explore ' . e($d['series_name']) . ' Schedule &amp; Standings</a></p>';

        // Editorial Footer & Cricwire Games Promo Block
        $gamesUrl = url('/games');
        $html .= '<hr>';
        $html .= '<p><em>Covered by Cricwire Editorial Team.</em></p>';
        $html .= '<div style="background:#0f172a;color:#f8fafc;padding:16px 20px;border-radius:10px;border:1px solid #334155;margin-top:16px;">';
        $html .= '<h4 style="margin:0 0 8px 0;color:#fbbf24;">Play 1v1 Captain vs Captain Squad Runs Battle on Cricwire!</h4>';
        $html .= '<p style="margin:0 0 10px 0;color:#cbd5e1;">Think you can outpick your friends? Build your <strong>5v5 or 3v3</strong> squad, challenge rivals in live <strong>Squad Runs Battles</strong>, and follow ultra-fast live cricket scores on Cricwire.</p>';
        $html .= '<p style="margin:0;"><a href="' . e($gamesUrl) . '" style="color:#34d399;font-weight:bold;text-decoration:underline;">Play Squad Battles Now on /games &rarr;</a></p>';
        $html .= '</div>';

        return $html;
    }

    private function buildBattingTable(array $batters): string
    {
        $html = '<div style="overflow-x:auto;margin-bottom:16px;">';
        $html .= '<table style="width:100%;border-collapse:collapse;font-size:14px;">';
        $html .= '<thead><tr style="background:#1e293b;color:#f8fafc;text-align:left;">';
        $html .= '<th style="padding:8px 10px;">Batter</th>';
        $html .= '<th style="padding:8px 10px;">Dismissal</th>';
        $html .= '<th style="padding:8px 10px;">R</th>';
        $html .= '<th style="padding:8px 10px;">B</th>';
        $html .= '<th style="padding:8px 10px;">4s</th>';
        $html .= '<th style="padding:8px 10px;">6s</th>';
        $html .= '<th style="padding:8px 10px;">SR</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($batters as $b) {
            if (!is_array($b)) {
                continue;
            }
            $name = $b['name'] ?? $b['batsman'] ?? '—';
            $out = $b['out_by'] ?? $b['dismissal'] ?? $b['status'] ?? 'not out';
            $runs = $b['run'] ?? $b['runs'] ?? '0';
            $balls = $b['ball'] ?? $b['balls'] ?? '0';
            $fours = $b['fours'] ?? $b['4s'] ?? '0';
            $sixes = $b['sixes'] ?? $b['6s'] ?? '0';
            $sr = $b['strike_rate'] ?? $b['sr'] ?? '0.00';

            $html .= '<tr style="border-bottom:1px solid #334155;">';
            $html .= '<td style="padding:8px 10px;font-weight:600;">' . e((string) $name) . '</td>';
            $html .= '<td style="padding:8px 10px;">' . e((string) $out) . '</td>';
            $html .= '<td style="padding:8px 10px;font-weight:600;">' . e((string) $runs) . '</td>';
            $html .= '<td style="padding:8px 10px;">' . e((string) $balls) . '</td>';
            $html .= '<td style="padding:8px 10px;">' . e((string) $fours) . '</td>';
            $html .= '<td style="padding:8px 10px;">' . e((string) $sixes) . '</td>';
            $html .= '<td style="padding:8px 10px;">' . e((string) $sr) . '</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table></div>';
        return $html;
    }

    private function buildBowlingTable(array $bowlers): string
    {
        $html = '<div style="overflow-x:auto;margin-bottom:16px;">';
        $html .= '<table style="width:100%;border-collapse:collapse;font-size:14px;">';
        $html .= '<thead><tr style="background:#1e293b;color:#f8fafc;text-align:left;">';
        $html .= '<th style="padding:8px 10px;">Bowler</th>';
        $html .= '<th style="padding:8px 10px;">O</th>';
        $html .= '<th style="padding:8px 10px;">M</th>';
        $html .= '<th style="padding:8px 10px;">R</th>';
        $html .= '<th style="padding:8px 10px;">W</th>';
        $html .= '<th style="padding:8px 10px;">Econ</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($bowlers as $bw) {
            if (!is_array($bw)) {
                continue;
            }
            $name = $bw['name'] ?? $bw['bowler'] ?? '—';
            $overs = $bw['over'] ?? $bw['overs'] ?? '0';
            $maidens = $bw['maiden'] ?? $bw['maidens'] ?? '0';
            $runs = $bw['run'] ?? $bw['runs'] ?? '0';
            $wickets = $bw['wicket'] ?? $bw['wickets'] ?? '0';
            $econ = $bw['economy'] ?? $bw['econ'] ?? '0.00';

            $html .= '<tr style="border-bottom:1px solid #334155;">';
            $html .= '<td style="padding:8px 10px;font-weight:600;">' . e((string) $name) . '</td>';
            $html .= '<td style="padding:8px 10px;">' . e((string) $overs) . '</td>';
            $html .= '<td style="padding:8px 10px;">' . e((string) $maidens) . '</td>';
            $html .= '<td style="padding:8px 10px;">' . e((string) $runs) . '</td>';
            $html .= '<td style="padding:8px 10px;font-weight:600;">' . e((string) $wickets) . '</td>';
            $html .= '<td style="padding:8px 10px;">' . e((string) $econ) . '</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table></div>';
        return $html;
    }

    private function buildPlayingXiSection(array $playingXi, string $teamA, string $teamB): string
    {
        if (empty($playingXi)) {
            return '';
        }

        $teamAPlayers = $this->extractPlayerNames($playingXi['team_a']['player'] ?? $playingXi['team_a'] ?? []);
        $teamBPlayers = $this->extractPlayerNames($playingXi['team_b']['player'] ?? $playingXi['team_b'] ?? []);

        if (empty($teamAPlayers) && empty($teamBPlayers)) {
            return '';
        }

        $html = '<h3>Playing XI</h3>';
        if (!empty($teamAPlayers)) {
            $html .= '<p><strong>' . e($teamA) . ':</strong> ' . e(implode(', ', $teamAPlayers)) . '</p>';
        }
        if (!empty($teamBPlayers)) {
            $html .= '<p><strong>' . e($teamB) . ':</strong> ' . e(implode(', ', $teamBPlayers)) . '</p>';
        }

        return $html;
    }

    private function extractPlayerNames(array $players): array
    {
        $names = [];
        foreach ($players as $p) {
            if (is_string($p) && trim($p) !== '') {
                $names[] = trim($p);
            } elseif (is_array($p) && !empty($p['name'])) {
                $names[] = trim((string) $p['name']);
            }
        }
        return $names;
    }

    private function extractInnings(array $scorecard): array
    {
        if (isset($scorecard['scorecard']) && is_array($scorecard['scorecard'])) {
            return $scorecard['scorecard'];
        }
        if (isset($scorecard[0]) && is_array($scorecard[0])) {
            return $scorecard;
        }
        return [];
    }

    private function splitTeams(?string $title): array
    {
        if (!$title) {
            return [];
        }
        $parts = preg_split('/\s+vs\s+/i', $title, 2);
        return array_map('trim', $parts ?: []);
    }

    private function firstNonEmpty(array $candidates, string $default): string
    {
        foreach ($candidates as $val) {
            if (is_string($val) && trim($val) !== '') {
                return trim($val);
            }
        }
        return $default;
    }

    private function uniqueSlug(string $base): string
    {
        $slug = Str::slug($base);
        $original = $slug;
        $i = 1;
        while (NewsArticle::where('slug', $slug)->exists()) {
            $slug = "{$original}-{$i}";
            $i++;
        }
        return $slug;
    }
}
