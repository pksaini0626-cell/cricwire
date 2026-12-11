@php
    $seriesName = trim((string) ($match['league_name'] ?? $match['series_name'] ?? $match['series'] ?? 'Cricket Match'));
    $leagueSeason = trim((string) ($match['league_season'] ?? ''));
    $leagueDisplay = $seriesName . ($leagueSeason !== '' && !str_contains($seriesName, $leagueSeason) ? ' / ' . $leagueSeason : '');
    $homeTeamName = trim((string) ($match['event_home_team'] ?? $teamAName ?? 'Team A'));
    $awayTeamName = trim((string) ($match['event_away_team'] ?? $teamBName ?? 'Team B'));
    $eventType = trim((string) ($match['event_type'] ?? $match['format'] ?? $match['match_type'] ?? ''));
    $matchTitleLine = "{$homeTeamName} VS {$awayTeamName}" . ($eventType !== '' ? " - {$eventType}" : '') . ($leagueSeason !== '' ? " {$leagueSeason}" : '');

    $homeLogo = trim((string) ($match['event_home_team_logo'] ?? $match['team_a_img'] ?? ''));
    $awayLogo = trim((string) ($match['event_away_team_logo'] ?? $match['team_b_img'] ?? ''));
    $makeInitials = static function (string $name): string {
        $words = preg_split('/\s+/', trim($name)) ?: [];
        if (count($words) >= 2) {
            return strtoupper(mb_substr($words[0], 0, 1) . mb_substr(end($words), 0, 1));
        }
        return strtoupper(mb_substr($name, 0, 2));
    };
    $homeInitials = $makeInitials($homeTeamName);
    $awayInitials = $makeInitials($awayTeamName);

    $eventStatusRaw = trim((string) ($match['event_status'] ?? ''));
    $eventStatusLower = strtolower($eventStatusRaw);
    $eventLiveFlag = (string) ($match['event_live'] ?? ($isLive ? '1' : '0'));
    $isEventFinished = $eventLiveFlag === '0' && $isFinished;

    $matchDesc = trim((string) ($match['match_desc'] ?? $match['matchs'] ?? $match['format'] ?? ''));
    $statusNote = trim((string) ($match['event_status_info'] ?? $match['result'] ?? $match['need_run_ball'] ?? $match['status'] ?? ''));
    $eventStatusInfo = trim((string) ($match['event_status_info'] ?? ''));
    $homeRr = trim((string) ($match['event_home_rr'] ?? $match['home_rr'] ?? ''));
    $awayRr = trim((string) ($match['event_away_rr'] ?? $match['away_rr'] ?? ''));
    $tossText = trim((string) ($tossState['toss_text'] ?? $match['toss'] ?? ''));
    $venueText = trim((string) ($matchFacts['venue'] ?? $match['venue'] ?? ''));
    if (strtolower($venueText) === 'venue info') {
        $venueText = '';
    }
    $formatLabel = strtoupper(trim((string) ($match['format'] ?? $match['match_type'] ?? 'CRICKET')));
    $umpiresText = is_array($matchFacts['umpires'] ?? null)
        ? implode(', ', array_filter($matchFacts['umpires']))
        : trim((string) ($match['umpire'] ?? $matchFacts['umpires'] ?? ''));
    $refereeText = trim((string) ($match['referee'] ?? $matchFacts['referee'] ?? ''));
    $scheduledText = trim((string) ($match['start_time_ist'] ?? $match['match_date'] ?? $match['date_wise'] ?? ''));
    $momText = trim((string) ($match['event_man_of_match'] ?? $match['man_of_match'] ?? $match['man_of_the_match'] ?? $match['mom'] ?? $matchFacts['man_of_the_match'] ?? $matchFacts['mom'] ?? ''));
    $resultText = trim((string) ($match['event_status_info'] ?? $match['result'] ?? ($isFinished ? ($match['status'] ?? '') : '')));

    $lastUpper = strtoupper($lastBallLabel);
    $centerBallClass = match (true) {
        $lastUpper === '6' => 'text-4xl font-bold text-emerald-400',
        str_contains($lastUpper, 'W') => 'text-3xl font-semibold text-rose-400',
        $lastUpper === '4' => 'text-3xl font-semibold text-blue-400',
        default => 'text-2xl font-medium text-slate-200',
    };
@endphp

<style>
    .cw-recent-balls-strip {
        display: flex;
        align-items: center;
        gap: 6px;
        overflow-x: auto;
        white-space: nowrap;
        padding: 8px 4px;
        scrollbar-width: none;
        -ms-overflow-style: none;
        -webkit-overflow-scrolling: touch;
        scroll-snap-type: x proximity;
        cursor: grab;
        user-select: none;
    }
    .cw-recent-balls-strip::-webkit-scrollbar {
        display: none;
    }
    .cw-recent-balls-strip.is-dragging {
        cursor: grabbing;
    }
</style>

<div
    class="min-h-screen bg-[#070B12] text-[#F8FAFC] flex flex-col"
    @if($pollSeconds > 0) wire:poll.{{ $pollSeconds }}s @endif
    x-data="{
        winProb: @js($match['win_probability'] ?? ['available' => false])
    }"
>
    <x-header />

    <main class="flex-1 w-full max-w-7xl mx-auto px-3 sm:px-5 py-3.5 pb-24 sm:pb-12">
        @if(!empty($loadFailed))
            <section class="rounded-2xl bg-[#111B2B] border border-[#253248] p-6 text-center space-y-3 my-6">
                <p class="text-sm text-slate-300">Score unavailable right now. Please refresh.</p>
                <button
                    type="button"
                    wire:click="$refresh"
                    class="px-4 py-2 rounded-xl bg-amber-500 text-slate-950 text-xs font-semibold hover:bg-amber-400 transition"
                >
                    Retry
                </button>
            </section>
        @else
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
            <div class="lg:col-span-8 space-y-3">
        <!-- Top Breadcrumb & Match Hierarchy -->
        <div class="space-y-1">
            <div class="flex items-center justify-between gap-2 text-xs text-slate-400">
                <a href="{{ route('home') }}" wire:navigate class="inline-flex items-center gap-1 hover:text-amber-400 transition">
                    <span>←</span>
                    <span>Live Scores</span>
                </a>
                <span class="truncate text-slate-400">{{ $leagueDisplay }}</span>
            </div>
            <h1 class="text-sm sm:text-base font-bold text-white tracking-tight">{{ $matchTitleLine }}</h1>
        </div>

        <!-- 1. MATCH SCREEN BOX -->
        <section class="rounded-2xl bg-[#111B2B] border {{ $isNoBall ? 'border-amber-400 animate-pulse' : 'border-[#253248]' }} p-3.5 sm:p-4 shadow-lg flex flex-col justify-between min-h-[156px]">
            <!-- Top Row: Right Live Indicator (12px, 2px green blinking dot) -->
            <div class="flex items-center justify-end gap-2">

                @if($eventStatusLower === 'not covered live')
                    {{-- Hidden when Not covered Live --}}
                @elseif($eventStatusLower === 'stumps')
                    <div class="inline-flex items-center gap-1.5 text-xs font-medium text-amber-400">
                        <span class="w-2 h-2 rounded-full bg-amber-400"></span>
                        <span>Stumps</span>
                    </div>
                @elseif($eventStatusLower === 'innings break')
                    <div class="inline-flex items-center gap-1.5 text-xs font-medium text-amber-300">
                        <span>⏸</span>
                        <span>Innings Break</span>
                    </div>
                @elseif($eventStatusLower === 'cancelled')
                    <span class="text-xs font-medium text-rose-400">Cancelled</span>
                @elseif($eventStatusLower === 'delayed')
                    <span class="text-xs font-medium text-amber-400">Delayed</span>
                @elseif($eventStatusLower === 'in progress' || $isLive)
                    <div class="inline-flex items-center gap-1.5 text-xs font-normal text-emerald-400">
                        <span class="w-2 h-2 rounded-full bg-emerald-400 animate-ping"></span>
                        <span>live</span>
                    </div>
                @elseif($isFinished)
                    <span class="text-xs font-normal text-slate-400">finished</span>
                @else
                    <span class="text-xs font-normal text-amber-400">upcoming</span>
                @endif
            </div>

            <!-- Center: Last Ball Update -->
            <div class="py-4 flex flex-col items-center justify-center text-center">
                @if($isNoBall)
                    <div class="text-sm font-semibold text-amber-300 tracking-wide animate-pulse">
                        NO BALL • FREE HIT
                    </div>
                @elseif($isFinished && ($statusNote !== '' || $resultText !== ''))
                    <div class="text-sm font-medium text-emerald-400 px-2">{{ $resultText !== '' ? $resultText : $statusNote }}</div>
                @else
                    <div class="{{ $centerBallClass }}">
                        {{ $lastBallLabel }}
                    </div>
                    @if($eventStatusInfo !== '')
                        <div class="mt-1 text-xs font-medium text-amber-300/90 px-2">{{ $eventStatusInfo }}</div>
                    @endif
                @endif
            </div>

            <!-- Bottom: Team 1 Score & Team 2 Score with Logos / Initials Fallback -->
            <div class="flex items-center justify-between gap-3 pt-2.5 border-t border-slate-800/80 text-xs sm:text-sm">
                <div class="flex items-center gap-2 font-mono text-slate-100 truncate">
                    @if($homeLogo !== '')
                        <img src="{{ $homeLogo }}" alt="{{ $homeTeamName }}" width="24" height="24" class="w-6 h-6 rounded-full object-cover bg-slate-800 shrink-0" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                        <span style="display:none" class="w-6 h-6 rounded-full bg-amber-500/20 border border-amber-500/40 text-amber-300 text-[10px] font-bold items-center justify-center shrink-0">{{ $homeInitials }}</span>
                    @else
                        <span class="w-6 h-6 rounded-full bg-amber-500/20 border border-amber-500/40 text-amber-300 text-[10px] font-bold flex items-center justify-center shrink-0">{{ $homeInitials }}</span>
                    @endif
                    <span class="text-amcsber-400 font-medium">{{ $teamAShort }}</span>
                    <span>{{ $scoreA !== '' ? $scoreA : ($isUpcoming ? 'Yet to bat' : '-') }}</span>
                    @if($homeRr !== '')
                        <span class="text-[11px] text-slate-400">RR {{ $homeRr }}</span>
                    @endif
                </div>
                @if($scoreB !== '')
                    <div class="flex items-center gap-2 font-mono text-slate-100 truncate text-right">
                        @if($awayRr !== '')
                            <span class="text-[11px] text-slate-400">RR {{ $awayRr }}</span>
                        @endif
                        <span class="text-cyan-400 font-medium">{{ $teamBShort }}</span>
                        <span>{{ $scoreB !== '' ? $scoreB : ($isUpcoming ? 'Yet to bat' : '-') }}</span>
                        <!-- <span>{{ $scoreB }}</span> -->
                        @if($awayLogo !== '')
                            <img src="{{ $awayLogo }}" alt="{{ $awayTeamName }}" width="24" height="24" class="w-6 h-6 rounded-full object-cover bg-slate-800 shrink-0" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                            <span style="display:none" class="w-6 h-6 rounded-full bg-cyan-500/20 border border-cyan-500/40 text-cyan-300 text-[10px] font-bold items-center justify-center shrink-0">{{ $awayInitials }}</span>
                        @else
                            <span class="w-6 h-6 rounded-full bg-cyan-500/20 border border-cyan-500/40 text-cyan-300 text-[10px] font-bold flex items-center justify-center shrink-0">{{ $awayInitials }}</span>
                        @endif
                    </div>
                @endif
            </div>
            @if($isLive && ($needText !== '' || $currentRR !== null || $rrrData !== null))
                <div class="mt-2 pt-2 border-t border-[#253248] flex flex-wrap items-center justify-between gap-2 text-xs">
                    @if($isSecondInnings && $needText !== '')
                        <span class="text-amber-300 font-medium">{{ $needText }}</span>
                    @elseif(!$isSecondInnings && $currentRR !== null)
                        <span class="text-slate-300 font-mono">CRR {{ $currentRR }}</span>
                    @else
                        <span></span>
                    @endif
                    <div class="flex items-center gap-2 font-mono text-slate-300">
                        @if($currentRR !== null && $isSecondInnings)
                            <span>RR {{ $currentRR }}</span>
                        @endif
                        @if($isSecondInnings && $rrrData !== null && ($rrrData['rrr'] ?? '') !== '')
                            @if($currentRR !== null)
                                <span class="text-slate-500">&bull;</span>
                            @endif
                            <span class="text-cyan-300">RRR {{ $rrrData['rrr'] }}</span>
                        @endif
                    </div>
                </div>
            @endif
        </section>

        @if($isFinished && $momText !== '')
            <x-mom-card :momText="$momText" />
        @endif

        <!-- 2. RECENT BALLS SLIDER (Last 12 Balls, Grouped by Over, No Visible Scrollbar) -->
        @if(!empty($recentBalls))
            <section class="rounded-xl bg-[#111B2B] border border-[#253248] px-3 py-1.5">
                <div
                    x-data="{
                        isDown: false,
                        startX: 0,
                        startScroll: 0,
                        onMouseDown(e) {
                            this.isDown = true;
                            this.startX = e.pageX - $el.offsetLeft;
                            this.startScroll = $el.scrollLeft;
                            $el.classList.add('is-dragging');
                        },
                        onMouseMove(e) {
                            if (!this.isDown) return;
                            e.preventDefault();
                            const x = e.pageX - $el.offsetLeft;
                            const dx = x - this.startX;
                            $el.scrollLeft = this.startScroll - dx;
                        },
                        onMouseUp() {
                            this.isDown = false;
                            $el.classList.remove('is-dragging');
                        },
                        onTouchStart(e) {
                            if (!e.touches || !e.touches.length) return;
                            this.isDown = true;
                            this.startX = e.touches[0].pageX - $el.offsetLeft;
                            this.startScroll = $el.scrollLeft;
                        },
                        onTouchMove(e) {
                            if (!this.isDown || !e.touches || !e.touches.length) return;
                            const x = e.touches[0].pageX - $el.offsetLeft;
                            const dx = x - this.startX;
                            $el.scrollLeft = this.startScroll - dx;
                        },
                        onTouchEnd() {
                            this.isDown = false;
                        },
                        onWheel(e) {
                            if (e.deltaY !== 0) {
                                $el.scrollLeft += e.deltaY;
                                e.preventDefault();
                            }
                        }
                    }"
                    @mousedown="onMouseDown($event)"
                    @mousemove.window="onMouseMove($event)"
                    @mouseup.window="onMouseUp()"
                    @touchstart.passive="onTouchStart($event)"
                    @touchmove.passive="onTouchMove($event)"
                    @touchend="onTouchEnd()"
                    @wheel="onWheel($event)"
                    class="cw-recent-balls-strip"
                >
                    @foreach($recentBalls as $item)
                        @php
                            $kind = is_array($item) ? ($item['kind'] ?? 'ball') : 'ball';
                        @endphp
                        @if($kind === 'over_label')
                            <span class="rounded-full bg-[#0B1220] border border-[#253248] text-white text-[11px] font-semibold px-2 py-1 shrink-0">
                                {{ $item['label'] ?? '' }}
                            </span>
                        @elseif($kind === 'empty')
                            <span class="w-8 h-8 rounded-full border border-dashed border-slate-500 shrink-0 inline-block"></span>
                        @else
                            @php
                                $label = is_array($item)
                                    ? trim((string) ($item['display'] ?? $item['label'] ?? '0'))
                                    : trim((string) $item);
                                $type = is_array($item) ? strtolower((string) ($item['type'] ?? '')) : '';
                                $color = is_array($item) ? strtolower((string) ($item['color'] ?? '')) : '';
                                $upper = strtoupper($label);
                                $ballClass = match (true) {
                                    $type === 'wicket' || $color === 'red' || $upper === 'W' => 'bg-red-600 text-white font-black border border-red-400 shadow-sm shadow-red-600/40',
                                    $type === 'wide' || $type === 'noball' || $color === 'orange' || str_starts_with($upper, 'WD') || str_starts_with($upper, 'NB') => 'bg-orange-600 text-white',
                                    $type === 'legbye' || $type === 'bye' || $color === 'light_grey' || str_starts_with($upper, '=') => 'bg-white text-slate-900 border border-slate-300',
                                    $type === 'four' || $color === 'blue' || $upper === '4' => 'bg-blue-600 text-white',
                                    $type === 'six' || $color === 'green' || $upper === '6' => 'bg-emerald-600 text-white',
                                    $type === 'dot' || $color === 'grey' || $upper === '0' => 'bg-slate-600 text-slate-200',
                                    default => 'bg-[#1A2639] text-white border border-[#2D3E58]',
                                };
                            @endphp
                            <span class="w-8 h-8 rounded-full flex items-center justify-center text-[13px] font-bold shrink-0 {{ $ballClass }}">
                                {{ $label !== '' ? $label : '0' }}
                            </span>
                        @endif
                    @endforeach
                </div>
            </section>
        @endif

        @if($isLive && \App\Helpers\SystemSetting::isMarketRatesEnabled())
            <section
                x-show="winProb && winProb.available === true"
                x-cloak
                class="bg-slate-900/90 border border-slate-800 rounded-2xl p-3.5 sm:p-4 shadow-lg space-y-2.5"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[11px] font-semibold tracking-wider uppercase text-slate-300">📊 REAL-TIME WIN PROBABILITY</span>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-medium bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">Live Analytics</span>
                </div>

                <div class="flex items-center justify-between text-xs sm:text-sm font-semibold">
                    <span class="text-amber-400">
                        {{ $teamAShort }} <span class="font-mono font-bold" x-text="(winProb.home_pct ?? 0) + '%'"></span>
                    </span>
                    <span class="text-slate-400" x-show="winProb.draw_pct !== null">
                        DRAW <span class="font-mono font-bold" x-text="(winProb.draw_pct ?? 0) + '%'"></span>
                    </span>
                    <span class="text-sky-400">
                        {{ $teamBShort }} <span class="font-mono font-bold" x-text="(winProb.away_pct ?? 0) + '%'"></span>
                    </span>
                </div>

                <div class="h-2.5 rounded-full overflow-hidden flex bg-slate-800">
                    <div
                        class="h-full bg-amber-400 transition-all duration-700 ease-out"
                        :style="'width: ' + (winProb.home_pct ?? 0) + '%'"
                    ></div>
                    <div
                        x-show="winProb.draw_pct !== null"
                        class="h-full bg-slate-400 transition-all duration-700 ease-out"
                        :style="'width: ' + (winProb.draw_pct ?? 0) + '%'"
                    ></div>
                    <div
                        class="h-full bg-sky-400 transition-all duration-700 ease-out"
                        :style="'width: ' + (winProb.away_pct ?? 0) + '%'"
                    ></div>
                </div>

                <div class="flex items-center justify-between text-[11px] text-slate-400 pt-1">
                    <span x-show="winProb.fetched_at_ist">
                        Updated: <span class="font-mono text-slate-300" x-text="winProb.fetched_at_ist || winProb.updated_at"></span>
                        <span x-show="winProb.fetched_at" x-text="' - ' + Math.max(0, Math.floor(Date.now() / 1000) - winProb.fetched_at) + 's ago'"></span>
                    </span>
                    <span x-show="winProb.stale_provider === true" class="text-slate-500">
                        Odds not updating from provider
                    </span>
                </div>

                @if(!empty($winModalRow))
                    <div class="flex items-center justify-between pt-2 border-t border-slate-800/80">
                        <div class="flex items-center gap-2">
                            <span class="text-xs font-semibold text-slate-200">{{ $winModalRow['team'] }}</span>
                            <span x-show="winProb.fetched_at_ist" class="text-[10px] text-slate-400 font-mono" x-text="'Updated ' + winProb.fetched_at_ist"></span>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <span class="px-2.5 py-1 rounded bg-emerald-600 text-white font-mono text-xs font-bold">{{ $winModalRow['min_rate'] }}</span>
                            <span class="px-2.5 py-1 rounded bg-rose-600 text-white font-mono text-xs font-bold">{{ $winModalRow['max_rate'] }}</span>
                        </div>
                    </div>
                @endif
            </section>
        @endif

        <!-- 3. INNINGS CONTEXT LINE (2nd Innings Run Needed / Over Pending OR 1st Innings Predicted Score) -->
        @if($isLive && $isSecondInnings && ($runNeeded !== null || $overPending !== null))
            <section class="rounded-xl bg-[#111B2B] border border-[#253248] px-3.5 py-2.5 flex items-center justify-between text-xs text-slate-200">
                <span>Run needed <span class="font-mono text-amber-400 font-medium">{{ $runNeeded ?? '-' }}</span></span>
                <span>Over pending <span class="font-mono text-cyan-400 font-medium">{{ $overPending ?? '-' }}</span></span>
            </section>
        @endif

        <!-- 4. LIVE BATTERS, PARTNERSHIP & BOWLER -->
        @if($isLive && (!empty($liveBatters) || !empty($liveBowlers)))
            <section class="rounded-2xl bg-[#111B2B] border border-[#253248] p-3.5 space-y-3 text-xs">
                @if(!empty($liveBatters))
                    <div class="overflow-x-auto">
                        <table class="w-full text-left">
                            <thead>
                                <tr class="text-slate-400 border-b border-slate-800 text-[11px] font-normal">
                                    <th class="pb-1.5 font-normal">Batter</th>
                                    <th class="pb-1.5 text-right font-normal">R</th>
                                    <th class="pb-1.5 text-right font-normal">B</th>
                                    <th class="pb-1.5 text-right font-normal">4s</th>
                                    <th class="pb-1.5 text-right font-normal">6s</th>
                                    <th class="pb-1.5 text-right font-normal">SR</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-800/60">
                                @foreach($liveBatters as $batter)
                                    <tr>
                                        <td class="py-1.5 pr-2 text-slate-100 font-medium">{{ $batter['name'] }}</td>
                                        <td class="py-1.5 text-right font-mono text-amber-400">{{ $batter['runs'] }}</td>
                                        <td class="py-1.5 text-right font-mono text-slate-300">{{ $batter['balls'] }}</td>
                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $batter['fours'] }}</td>
                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $batter['sixes'] }}</td>
                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $batter['strike_rate'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @if($partnershipText !== '')
                    <div class="text-xs text-slate-300 pt-1.5 border-t border-slate-800/70">
                        Partnership - <span class="font-mono text-amber-400">{{ $partnershipText }}</span>
                    </div>
                @endif

                @if(!empty($liveBowlers))
                    <div class="overflow-x-auto pt-1.5 border-t border-slate-800/70">
                        <table class="w-full text-left">
                            <thead>
                                <tr class="text-slate-400 border-b border-slate-800 text-[11px] font-normal">
                                    <th class="pb-1.5 font-normal">Bowler</th>
                                    <th class="pb-1.5 text-right font-normal">O</th>
                                    <th class="pb-1.5 text-right font-normal">M</th>
                                    <th class="pb-1.5 text-right font-normal">R</th>
                                    <th class="pb-1.5 text-right font-normal">W</th>
                                    <th class="pb-1.5 text-right font-normal">ER</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-800/60">
                                @foreach($liveBowlers as $bowler)
                                    <tr>
                                        <td class="py-1.5 pr-2 text-slate-100 font-medium">{{ $bowler['name'] }}</td>
                                        <td class="py-1.5 text-right font-mono text-slate-300">{{ $bowler['overs'] }}</td>
                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bowler['maidens'] }}</td>
                                        <td class="py-1.5 text-right font-mono text-slate-300">{{ $bowler['runs'] }}</td>
                                        <td class="py-1.5 text-right font-mono text-cyan-400">{{ $bowler['wickets'] }}</td>
                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bowler['economy'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endif

        <!-- 6. SESSION SECTION (ONLY rendered when session is available) -->
        @if($hasValidSession)
            <section class="rounded-2xl bg-[#111B2B] border border-emerald-500/25 p-3.5 flex items-center justify-between gap-3 text-xs">
                <div>
                    <span class="text-[11px] text-emerald-400 block">Session</span>
                    <span class="text-sm font-medium text-white">{{ $sessionOver }} Over Runs</span>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <span class="bg-rose-600 text-white font-mono text-xs px-3 py-1.5 rounded-lg min-w-[48px] text-center">{{ $sessionMin }}</span>
                    <span class="bg-emerald-600 text-white font-mono text-xs px-3 py-1.5 rounded-lg min-w-[48px] text-center">{{ $sessionMax }}</span>
                </div>
            </section>
        @endif

        <!-- 7. NAV TABS: Commentary | Scorecard | Info | Points Table -->
        <nav class="grid grid-cols-4 gap-1.5 bg-[#0D1422] p-1 rounded-xl border border-[#253248]">
            @foreach(['commentary' => 'Commentary', 'scorecard' => 'Scorecard', 'info' => 'Info', 'pointstable' => 'Points Table'] as $tKey => $tLabel)
                @php
                    $tabUrl = (!empty($seriesSlug) && !empty($matchSlug))
                        ? route('match.detail', ['seriesSlug' => $seriesSlug, 'tab' => $tKey, 'matchSlug' => $matchSlug])
                        : null;
                @endphp
                @if($tabUrl)
                    <a
                        href="{{ $tabUrl }}"
                        wire:click.prevent="setTab('{{ $tKey }}')"
                        class="block py-2 px-1.5 rounded-lg text-[11px] sm:text-xs transition text-center truncate cursor-pointer {{ $tab === $tKey ? 'bg-amber-500 text-slate-950 font-medium' : 'text-slate-300 hover:text-white' }}"
                    >
                        {{ $tLabel }}
                    </a>
                @else
                    <button
                        type="button"
                        wire:click="setTab('{{ $tKey }}')"
                        class="py-2 px-1.5 rounded-lg text-[11px] sm:text-xs transition text-center truncate cursor-pointer {{ $tab === $tKey ? 'bg-amber-500 text-slate-950 font-medium' : 'text-slate-300 hover:text-white' }}"
                    >
                        {{ $tLabel }}
                    </button>
                @endif
            @endforeach
        </nav>

        <!-- TAB CONTENT -->
        <section class="rounded-2xl bg-[#111B2B] border border-[#253248] p-3.5 sm:p-4 text-xs">
            <!-- Commentary Tab -->
            @if($tab === 'commentary')
            <div class="space-y-2">
                @if($isFinished && empty($commentaryData))
                    <p class="text-slate-400">Commentary is archived for completed matches.</p>
                @elseif(empty($commentaryData))
                    <p class="text-slate-400">Ball-by-ball commentary will appear once play begins.</p>
                @else
                    <div class="space-y-2" wire:key="commentary-list-{{ $matchId }}">
                        @foreach(array_slice($commentaryData, 0, $commentaryLimit) as $comm)
                            @php
                                if (!is_array($comm)) continue;
                                $cOver = $comm['over'] ?? $comm['overs'] ?? $comm['ball'] ?? '';
                                $cText = trim(strip_tags((string) ($comm['commentary'] ?? $comm['comm'] ?? $comm['text'] ?? $comm['post'] ?? '')));
                                $cRun = trim((string) ($comm['runs'] ?? $comm['run'] ?? $comm['event'] ?? ''));
                                $isWicket = !empty($comm['is_wicket']);
                                $wicketInfo = is_array($comm['wicket_info'] ?? null) ? $comm['wicket_info'] : null;
                                if ($cText === '' && $cOver === '' && !$isWicket) continue;
                            @endphp
                            <div class="flex items-start gap-2.5 {{ $isWicket ? 'bg-red-950/30 border-red-500/40' : 'bg-slate-950/60 border-slate-800/70' }} border rounded-xl p-2.5">
                                @if($cOver !== '')
                                    <span class="px-2 py-0.5 rounded bg-slate-800 text-amber-400 font-mono text-[11px] shrink-0 mt-0.5">{{ $cOver }}</span>
                                @endif
                                @if($isWicket)
                                    <span class="w-7 h-7 rounded-full bg-red-600 text-white font-black text-xs flex items-center justify-center shrink-0 shadow-sm">W</span>
                                @elseif($cRun !== '')
                                    <span class="px-1.5 py-0.5 rounded bg-slate-800 text-white font-mono text-[11px] shrink-0">{{ $cRun }}</span>
                                @endif
                                <div class="flex-1 min-w-0 space-y-1.5">
                                    @if($isWicket && $wicketInfo)
                                        <div class="rounded-lg bg-gradient-to-r from-red-950/90 to-rose-950/70 border border-red-500/40 px-3 py-2 space-y-1">
                                            <div class="flex flex-wrap items-center gap-2 text-xs">
                                                @if(!empty($wicketInfo['batter_name']))
                                                    <span class="font-bold text-white">{{ $wicketInfo['batter_name'] }}</span>
                                                @endif
                                                @if(!empty($wicketInfo['score']))
                                                    <span class="px-1.5 py-0.5 rounded bg-red-900/80 border border-red-500/40 text-red-100 font-mono text-[11px] font-semibold">{{ $wicketInfo['score'] }}</span>
                                                @endif
                                                @if(!empty($wicketInfo['wicket_no']))
                                                    <span class="px-1.5 py-0.5 rounded bg-red-600/30 text-red-200 text-[10px] font-bold uppercase tracking-wider">Wkt #{{ $wicketInfo['wicket_no'] }}</span>
                                                @endif
                                            </div>
                                            @if(!empty($wicketInfo['dismissal']))
                                                <div class="text-xs font-bold text-amber-200">{{ $wicketInfo['dismissal'] }}</div>
                                            @endif
                                        </div>
                                    @endif
                                    @if($cText !== '')
                                        <p class="text-slate-300 leading-relaxed">{{ $cText }}</p>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                    @if(count($commentaryData) > $commentaryLimit)
                        <div class="pt-2 text-center">
                            <button
                                type="button"
                                wire:click="loadMoreCommentary"
                                class="px-4 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 border border-slate-700 text-xs text-amber-400 transition"
                            >
                                Load More Commentary
                            </button>
                        </div>
                    @endif
                @endif
            </div>

            <!-- Scorecard Tab -->
            @elseif($tab === 'scorecard')
            <div class="space-y-4">
                @php
                    $inningsSource = isset($scorecardData['innings']) && is_array($scorecardData['innings'])
                        ? $scorecardData['innings']
                        : (is_array($scorecardData) ? $scorecardData : []);
                    $inningsList = [];
                    foreach ($inningsSource as $k => $inn) {
                        if (is_array($inn) && !in_array((string) $k, ['match_header', 'match_id', 'raw'], true)) {
                            $inningsList[] = $inn;
                        }
                    }
                @endphp

                @forelse($inningsList as $idx => $inning)
                    @php
                        $inTeam = $inning['team'] ?? [];
                        $inTeamName = $inning['bat_team'] ?? $inTeam['name'] ?? $inTeam['short_name'] ?? ('Innings ' . ($idx + 1));
                        $inScore = $inTeam['score'] ?? $inning['score'] ?? '';
                        $inWkts = $inTeam['wicket'] ?? $inning['wickets'] ?? 0;
                        $inOver = $inTeam['over'] ?? $inning['overs'] ?? '';
                        $inExtras = $inning['extras'] ?? ($inTeam['extras'] ?? null);
                        $inBatsmen = $inning['batsmen'] ?? $inning['batsman'] ?? [];
                        $inBowlers = $inning['bowlers'] ?? $inning['bolwer'] ?? $inning['bowler'] ?? [];
                        $extrasText = '';
                        if (is_array($inExtras)) {
                            $exTotal = $inExtras['total'] ?? $inExtras['t'] ?? array_sum(array_map('intval', $inExtras));
                            $extrasText = (string) $exTotal;
                        } elseif ($inExtras !== null) {
                            $extrasText = trim((string) preg_replace('/^extras\s*:\s*/i', '', (string) $inExtras));
                        }
                    @endphp
                    <div class="rounded-xl bg-slate-950/60 border border-slate-800/80 p-3 space-y-3">
                        <div class="flex items-center justify-between gap-2 pb-2 border-b border-slate-800">
                            <div class="text-xs sm:text-sm font-medium text-white">
                                {{ $inTeamName }}
                                <span class="text-amber-400 font-mono ml-1.5">{{ is_numeric($inScore) ? "{$inScore}/{$inWkts}" : $inScore }}</span>
                            </div>
                            <div class="text-right text-[11px] font-mono text-slate-400">
                                @if(!empty($inOver) && (float) $inOver > 0)
                                    <span>{{ $inOver }} Ov</span>
                                @endif
                                @if($extrasText !== '' && $extrasText !== '0')
                                    <span class="block text-[10px]">Extras: {{ $extrasText }}</span>
                                @endif
                            </div>
                        </div>

                        @if(!empty($inBatsmen) && is_array($inBatsmen))
                            <div class="overflow-x-auto -mx-1 px-1">
                                <table class="w-full text-left text-xs">
                                    <thead>
                                        <tr class="text-slate-400 border-b border-slate-800 text-[11px]">
                                            <th class="pb-2 pr-3 font-normal min-w-[130px]">Batter</th>
                                            <th class="pb-2 px-2 text-right font-normal whitespace-nowrap min-w-[34px]">R</th>
                                            <th class="pb-2 px-2 text-right font-normal whitespace-nowrap min-w-[34px]">B</th>
                                            <th class="pb-2 px-2 text-right font-normal whitespace-nowrap min-w-[34px]">4s</th>
                                            <th class="pb-2 px-2 text-right font-normal whitespace-nowrap min-w-[34px]">6s</th>
                                            <th class="pb-2 pl-2 text-right font-normal whitespace-nowrap min-w-[46px]">SR</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-800/50">
                                        @foreach($inBatsmen as $bat)
                                            @if(is_array($bat))
                                                @php
                                                    $batName = trim((string) ($bat['player'] ?? $bat['name'] ?? $bat['batsman'] ?? $bat['batsman_name'] ?? ''));
                                                    $batStatus = trim((string) ($bat['status'] ?? $bat['out_desc'] ?? $bat['dismissal'] ?? ''));
                                                @endphp
                                                @if($batName !== '')
                                                    <tr>
                                                        <td class="py-2 pr-3 min-w-[130px] max-w-[165px] sm:max-w-none align-top">
                                                            <div class="text-slate-100 font-medium break-words">{{ $batName }}</div>
                                                            @if($batStatus !== '')
                                                                <div class="text-[10px] text-slate-500 whitespace-normal break-words leading-snug mt-0.5">{{ $batStatus }}</div>
                                                            @endif
                                                        </td>
                                                        <td class="py-2 px-2 text-right font-mono text-amber-400 whitespace-nowrap align-top">{{ $bat['runs'] ?? $bat['run'] ?? $bat['r'] ?? 0 }}</td>
                                                        <td class="py-2 px-2 text-right font-mono text-slate-300 whitespace-nowrap align-top">{{ $bat['balls'] ?? $bat['ball'] ?? $bat['b'] ?? 0 }}</td>
                                                        <td class="py-2 px-2 text-right font-mono text-slate-400 whitespace-nowrap align-top">{{ $bat['fours'] ?? $bat['4s'] ?? 0 }}</td>
                                                        <td class="py-2 px-2 text-right font-mono text-slate-400 whitespace-nowrap align-top">{{ $bat['sixes'] ?? $bat['6s'] ?? 0 }}</td>
                                                        <td class="py-2 pl-2 text-right font-mono text-slate-400 whitespace-nowrap align-top">{{ $bat['strike_rate'] ?? $bat['sr'] ?? '-' }}</td>
                                                    </tr>
                                                @endif
                                            @endif
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        @if(!empty($inning['extras_text']))
                            <div class="flex items-center justify-between px-3 py-2 bg-slate-900/60 border-t border-slate-800/80 text-xs">
                                <span class="font-semibold text-slate-400">Extras</span>
                                <span class="font-mono font-semibold text-slate-200">{{ $inning['extras_text'] }}</span>
                            </div>
                        @endif

                        @if(!empty($inBowlers) && is_array($inBowlers))
                            <div class="overflow-x-auto -mx-1 px-1 pt-2 border-t border-slate-800/70">
                                <table class="w-full text-left text-xs">
                                    <thead>
                                        <tr class="text-slate-400 border-b border-slate-800 text-[11px]">
                                            <th class="pb-2 pr-3 font-normal min-w-[130px]">Bowler</th>
                                            <th class="pb-2 px-2 text-right font-normal whitespace-nowrap min-w-[38px]">O</th>
                                            <th class="pb-2 px-2 text-right font-normal whitespace-nowrap min-w-[34px]">M</th>
                                            <th class="pb-2 px-2 text-right font-normal whitespace-nowrap min-w-[34px]">R</th>
                                            <th class="pb-2 px-2 text-right font-normal whitespace-nowrap min-w-[34px]">W</th>
                                            <th class="pb-2 pl-2 text-right font-normal whitespace-nowrap min-w-[46px]">ER</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-800/50">
                                        @foreach($inBowlers as $bowl)
                                            @if(is_array($bowl))
                                                @php
                                                    $bowlName = trim((string) ($bowl['player'] ?? $bowl['name'] ?? $bowl['bowler'] ?? $bowl['bowler_name'] ?? ''));
                                                @endphp
                                                @if($bowlName !== '')
                                                    <tr>
                                                        <td class="py-2 pr-3 min-w-[130px] max-w-[165px] sm:max-w-none text-slate-100 font-medium break-words">{{ $bowlName }}</td>
                                                        <td class="py-2 px-2 text-right font-mono text-slate-300 whitespace-nowrap">{{ $bowl['overs'] ?? $bowl['over'] ?? $bowl['o'] ?? '0' }}</td>
                                                        <td class="py-2 px-2 text-right font-mono text-slate-400 whitespace-nowrap">{{ $bowl['maidens'] ?? $bowl['maiden'] ?? $bowl['m'] ?? 0 }}</td>
                                                        <td class="py-2 px-2 text-right font-mono text-slate-300 whitespace-nowrap">{{ $bowl['runs'] ?? $bowl['run'] ?? $bowl['r'] ?? 0 }}</td>
                                                        <td class="py-2 px-2 text-right font-mono text-cyan-400 whitespace-nowrap">{{ $bowl['wickets'] ?? $bowl['wicket'] ?? $bowl['w'] ?? 0 }}</td>
                                                        <td class="py-2 pl-2 text-right font-mono text-slate-400 whitespace-nowrap">{{ $bowl['economy'] ?? $bowl['eco'] ?? $bowl['er'] ?? '-' }}</td>
                                                    </tr>
                                                @endif
                                            @endif
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="text-slate-400">Scorecard is not available yet for this match.</p>
                @endforelse
            </div>

            <!-- Info Tab (Full table with '-' fallback, Man of the Match if finished, Match Result at the end) -->
            @elseif($tab === 'info')
            <div>
                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs">
                    <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                        <dt class="text-[11px] text-slate-500">Match</dt>
                        <dd class="text-slate-100 mt-0.5">{{ $teamAName }} vs {{ $teamBName }}</dd>
                    </div>
                    <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                        <dt class="text-[11px] text-slate-500">Series</dt>
                        <dd class="text-slate-100 mt-0.5">{{ $seriesName !== '' ? $seriesName : '-' }}</dd>
                    </div>
                    <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                        <dt class="text-[11px] text-slate-500">Format</dt>
                        <dd class="text-slate-100 mt-0.5">{{ $formatLabel !== '' ? $formatLabel : '-' }}</dd>
                    </div>
                    <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                        <dt class="text-[11px] text-slate-500">Toss</dt>
                        <dd class="text-amber-300 mt-0.5">{{ $tossText !== '' ? $tossText : '-' }}</dd>
                    </div>
                    <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                        <dt class="text-[11px] text-slate-500">Date &amp; Time (IST)</dt>
                        <dd class="text-slate-100 mt-0.5">{{ $scheduledText !== '' ? $scheduledText : '-' }}</dd>
                    </div>
                    <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                        <dt class="text-[11px] text-slate-500">Venue</dt>
                        <dd class="text-slate-100 mt-0.5">{{ $venueText !== '' ? $venueText : '-' }}</dd>
                    </div>
                    <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                        <dt class="text-[11px] text-slate-500">Umpires</dt>
                        <dd class="text-slate-100 mt-0.5">{{ $umpiresText !== '' ? $umpiresText : '-' }}</dd>
                    </div>
                    <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                        <dt class="text-[11px] text-slate-500">Match Referee</dt>
                        <dd class="text-slate-100 mt-0.5">{{ $refereeText !== '' ? $refereeText : '-' }}</dd>
                    </div>
                    @if($isFinished)
                        <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                            <dt class="text-[11px] text-slate-500">Man of the Match</dt>
                            <dd class="text-amber-400 mt-0.5">{{ $momText !== '' ? $momText : '-' }}</dd>
                        </div>
                    @endif
                    <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70 sm:col-span-2">
                        <dt class="text-[11px] text-slate-500">Match Result</dt>
                        <dd class="text-emerald-400 mt-0.5">{{ $resultText !== '' ? $resultText : '-' }}</dd>
                    </div>
                </dl>
            </div>

            <!-- Points Table Tab -->
            @elseif($tab === 'pointstable')
            <div>
                @if(empty($pointsTable))
                    <p class="text-slate-400">Points table is not available for this match.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead>
                                <tr class="text-slate-400 border-b border-slate-800 text-[11px]">
                                    <th class="pb-1.5 font-normal">Team</th>
                                    <th class="pb-1.5 text-right font-normal">P</th>
                                    <th class="pb-1.5 text-right font-normal">W</th>
                                    <th class="pb-1.5 text-right font-normal">L</th>
                                    <th class="pb-1.5 text-right font-normal">Pts</th>
                                    <th class="pb-1.5 text-right font-normal">NRR</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-800/50">
                                @foreach($pointsTable as $row)
                                    @if(is_array($row))
                                        <tr>
                                            <td class="py-1.5 pr-2 text-slate-100">{{ $row['team'] ?? $row['team_name'] ?? '-' }}</td>
                                            <td class="py-1.5 text-right font-mono text-slate-300">{{ $row['played'] ?? $row['p'] ?? 0 }}</td>
                                            <td class="py-1.5 text-right font-mono text-emerald-400">{{ $row['won'] ?? $row['w'] ?? 0 }}</td>
                                            <td class="py-1.5 text-right font-mono text-rose-400">{{ $row['lost'] ?? $row['l'] ?? 0 }}</td>
                                            <td class="py-1.5 text-right font-mono text-amber-400">{{ $row['points'] ?? $row['pts'] ?? 0 }}</td>
                                            <td class="py-1.5 text-right font-mono text-slate-400">{{ $row['nrr'] ?? '-' }}</td>
                                        </tr>
                                    @endif
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
            @if($isLive && ($needText !== '' || $currentRR !== null || $rrrData !== null))
                <div class="mt-2 pt-2 border-t border-[#253248] flex flex-wrap items-center justify-between gap-2 text-xs">
                    @if($isSecondInnings && $needText !== '')
                        <span class="text-amber-300 font-medium">{{ $needText }}</span>
                    @elseif(!$isSecondInnings && $currentRR !== null)
                        <span class="text-slate-300 font-mono">CRR {{ $currentRR }}</span>
                    @else
                        <span></span>
                    @endif
                    <div class="flex items-center gap-2 font-mono text-slate-300">
                        @if($currentRR !== null && $isSecondInnings)
                            <span>RR {{ $currentRR }}</span>
                        @endif
                        @if($isSecondInnings && $rrrData !== null && ($rrrData['rrr'] ?? '') !== '')
                            @if($currentRR !== null)
                                <span class="text-slate-500">&bull;</span>
                            @endif
                            <span class="text-cyan-300">RRR {{ $rrrData['rrr'] }}</span>
                        @endif
                    </div>
                </div>
            @endif
            @endif
        </section>
            </div>

            <!-- RIGHT SIDEBAR (4 cols sticky on desktop, stacked below on mobile) -->
            <aside class="lg:col-span-4 lg:sticky lg:top-20 space-y-4">
                <!-- 1. Key Stats Card -->
                <section class="rounded-2xl bg-[#111B2B] border border-[#253248] p-4 space-y-3">
                    <h3 class="text-xs font-bold uppercase tracking-wider text-slate-300">Key Stats</h3>

                    @if(!empty($keyStats['partnership']))
                        <div class="pt-2 border-t border-slate-800/80 space-y-1">
                            <div class="text-xs font-semibold text-slate-200">
                                Partnership: <span class="font-mono text-amber-400">{{ $keyStats['partnership'] }}</span>
                            </div>
                            @if(!empty($keyStats['partnership_batters']))
                                <div class="text-[11px] text-slate-400">{{ $keyStats['partnership_batters'] }}</div>
                            @endif
                        </div>
                    @endif

                    <div class="pt-2 border-t border-slate-800/80 space-y-1">
                        <div class="text-[11px] uppercase tracking-wider text-slate-400 font-semibold">Last Wicket</div>
                        <div class="text-xs text-slate-200">{{ $keyStats['last_wicket'] ?? 'No wicket fallen yet' }}</div>
                    </div>

                    @if(!empty($keyStats['toss']))
                        <div class="pt-2 border-t border-slate-800/80 space-y-1">
                            <div class="text-[11px] uppercase tracking-wider text-slate-400 font-semibold">Toss</div>
                            <div class="text-xs text-slate-200">{{ $keyStats['toss'] }}</div>
                        </div>
                    @endif

                    @if(!empty($keyStats['projected']))
                        <div class="pt-2 border-t border-slate-800/80 space-y-2">
                            <div class="flex items-center justify-between text-xs">
                                <span class="font-semibold text-slate-200">Projected Score</span>
                                <span class="text-[11px] text-slate-400">at current run rate</span>
                            </div>
                            <div class="overflow-x-auto">
                                <table class="w-full text-xs text-center border-collapse">
                                    <thead>
                                        <tr class="text-slate-400 border-b border-slate-800">
                                            <th class="py-1 text-left font-medium">Run Rate</th>
                                            @foreach($keyStats['projected']['columns'] as $col)
                                                <th class="py-1 font-mono {{ $col['is_crr'] ? 'text-amber-400 font-bold' : '' }}">{{ $col['rate_label'] }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr class="text-slate-200">
                                            <td class="py-1 text-left font-medium">{{ $keyStats['projected']['total_overs'] }} Overs</td>
                                            @foreach($keyStats['projected']['columns'] as $col)
                                                <td class="py-1 font-mono {{ $col['is_crr'] ? 'text-amber-400 font-bold' : '' }}">{{ $col['projected'] }}</td>
                                            @endforeach
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif
                </section>

                <!-- 2. Download App Card -->
                <section class="rounded-2xl bg-[#111B2B] border border-[#253248] p-4 space-y-3">
                    <div class="flex items-center gap-3">
                        <img src="{{ asset('images/cricwire-logo.png') }}" alt="Cricwire" class="w-10 h-10 rounded-xl object-contain bg-slate-900 p-1 border border-slate-800 shrink-0" onerror="this.style.display='none'">
                        <div>
                            <h3 class="text-sm font-bold text-white">Download the App</h3>
                            <p class="text-xs text-slate-400">Live scores, commentary and alerts on the go.</p>
                        </div>
                    </div>
                    <div class="inline-flex items-center px-3 py-1.5 rounded-lg bg-amber-500/15 text-amber-400 border border-amber-500/30 text-xs font-semibold">
                        Coming Soon
                    </div>
                </section>

                <!-- 3. Follow Us Card -->
                <section class="rounded-2xl bg-[#111B2B] border border-[#253248] p-4 space-y-3">
                    <h3 class="text-xs font-bold uppercase tracking-wider text-slate-300">Follow Us</h3>
                    <div class="flex flex-col gap-2.5 text-xs">
                        <a href="https://www.youtube.com/@cricwire.official" target="_blank" rel="noopener noreferrer" class="flex items-center space-x-2 text-slate-300 hover:text-red-400 transition">
                            <span class="w-5 h-5 rounded bg-red-600 flex items-center justify-center text-[10px] text-white font-bold">▶</span>
                            <span class="font-medium">YouTube</span>
                        </a>
                        <a href="https://instagram.com/cricwire.in" target="_blank" rel="noopener noreferrer" class="flex items-center space-x-2 text-slate-300 hover:text-pink-400 transition">
                            <span class="w-5 h-5 rounded bg-gradient-to-tr from-yellow-500 via-pink-500 to-purple-600 flex items-center justify-center text-[10px] text-white">📸</span>
                            <span class="font-medium">Instagram</span>
                        </a>
                        <a href="https://t.me/cricwireofficial" target="_blank" rel="noopener noreferrer" class="flex items-center space-x-2 text-slate-300 hover:text-sky-400 transition">
                            <span class="w-5 h-5 rounded bg-sky-500 flex items-center justify-center text-[10px] text-white font-bold">✈️</span>
                            <span class="font-medium">Telegram</span>
                        </a>
                    </div>
                </section>
            </aside>
        </div>

        <!-- CURRENT MATCHES SLIDER (Draggable) -->
        @if(!empty($currentMatches))
            <section class="mt-6 space-y-2.5">
                <div class="flex items-center justify-between">
                    <h2 class="text-sm font-bold text-white uppercase tracking-wider">Current Matches</h2>
                    <a href="{{ route('home') }}" wire:navigate class="text-xs text-amber-400 hover:underline">View All</a>
                </div>
                <div
                    x-data="{
                        isDown: false, startX: 0, startScroll: 0,
                        down(e) { this.isDown = true; this.startX = e.pageX - $el.offsetLeft; this.startScroll = $el.scrollLeft; },
                        move(e) { if (!this.isDown) return; e.preventDefault(); $el.scrollLeft = this.startScroll - (e.pageX - $el.offsetLeft - this.startX); },
                        up() { this.isDown = false; }
                    }"
                    @mousedown="down($event)" @mousemove="move($event)" @mouseup="up()" @mouseleave="up()"
                    class="flex gap-3 overflow-x-auto pb-2 cursor-grab active:cursor-grabbing select-none"
                    style="scrollbar-width: none;"
                >
                    @foreach($currentMatches as $cm)
                        @php
                            $cmId = $cm['match_id'] ?? $cm['event_key'] ?? '';
                            $cmUrl = \App\Services\Cricket\CricketUrlService::matchUrl($cm);
                            $cmTitle = trim((string) ($cm['team_a_short'] ?? $cm['team_a'] ?? 'T1')) . ' vs ' . trim((string) ($cm['team_b_short'] ?? $cm['team_b'] ?? 'T2'));
                            $cmStatus = trim((string) ($cm['event_status'] ?? $cm['status'] ?? 'Live'));
                        @endphp
                        <a href="{{ $cmUrl }}" wire:navigate class="min-w-[220px] max-w-[240px] shrink-0 rounded-xl bg-[#111B2B] border border-[#253248] hover:border-amber-400/50 p-3 space-y-1.5 transition">
                            <div class="flex items-center justify-between gap-2 text-[11px]">
                                <span class="text-emerald-400 font-medium truncate">{{ $cmStatus }}</span>
                                <span class="text-slate-500">{{ strtoupper((string) ($cm['format'] ?? $cm['event_type'] ?? '')) }}</span>
                            </div>
                            <div class="text-xs font-semibold text-white truncate">{{ $cmTitle }}</div>
                            <div class="text-[11px] font-mono text-slate-300 truncate">{{ $cm['score_a'] ?? '' }} {{ !empty($cm['score_b']) ? '• ' . $cm['score_b'] : '' }}</div>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif

        <!-- LATEST NEWS SLIDER (Draggable) -->
        @if(isset($latestNews) && $latestNews->isNotEmpty())
            <section class="mt-6 space-y-2.5">
                <div class="flex items-center justify-between">
                    <h2 class="text-sm font-bold text-white uppercase tracking-wider">Latest News</h2>
                    <a href="{{ route('news.index') }}" wire:navigate class="text-xs text-amber-400 hover:underline">All News</a>
                </div>
                <div
                    x-data="{
                        isDown: false, startX: 0, startScroll: 0,
                        down(e) { this.isDown = true; this.startX = e.pageX - $el.offsetLeft; this.startScroll = $el.scrollLeft; },
                        move(e) { if (!this.isDown) return; e.preventDefault(); $el.scrollLeft = this.startScroll - (e.pageX - $el.offsetLeft - this.startX); },
                        up() { this.isDown = false; }
                    }"
                    @mousedown="down($event)" @mousemove="move($event)" @mouseup="up()" @mouseleave="up()"
                    class="flex gap-3 overflow-x-auto pb-2 cursor-grab active:cursor-grabbing select-none"
                    style="scrollbar-width: none;"
                >
                    @foreach($latestNews as $article)
                        <a href="{{ route('news.show', ['article' => $article]) }}" wire:navigate class="min-w-[240px] max-w-[260px] shrink-0 rounded-xl bg-[#111B2B] border border-[#253248] hover:border-amber-400/50 overflow-hidden transition flex flex-col">
                            @if(!empty($article->image_url))
                                <img src="{{ $article->image_url }}" alt="{{ $article->title }}" class="w-full h-28 object-cover bg-slate-900" loading="lazy">
                            @endif
                            <div class="p-3 space-y-1 flex-1 flex flex-col justify-between">
                                <h3 class="text-xs font-semibold text-white line-clamp-2">{{ $article->title }}</h3>
                                <span class="text-[10px] text-slate-400">{{ optional($article->published_at)->diffForHumans() ?? '' }}</span>
                            </div>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif
        @endif
    </main>

    <x-footer />
    <x-bottom-nav />
</div>
