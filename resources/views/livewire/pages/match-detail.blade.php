@php
    $seriesName = trim((string) ($match['series_name'] ?? $match['series'] ?? 'Cricket Match'));
    $matchDesc = trim((string) ($match['match_desc'] ?? $match['matchs'] ?? $match['format'] ?? ''));
    $statusNote = trim((string) ($match['result'] ?? $match['need_run_ball'] ?? $match['status'] ?? ''));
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
    $momText = trim((string) ($match['man_of_the_match'] ?? $match['mom'] ?? $matchFacts['man_of_the_match'] ?? $matchFacts['mom'] ?? ''));
    $resultText = trim((string) ($match['result'] ?? ($isFinished ? ($match['status'] ?? '') : '')));

    $lastUpper = strtoupper($lastBallLabel);
    $centerBallClass = match (true) {
        $lastUpper === '6' => 'text-4xl font-bold text-emerald-400',
        str_contains($lastUpper, 'W') => 'text-3xl font-semibold text-rose-400',
        $lastUpper === '4' => 'text-3xl font-semibold text-blue-400',
        default => 'text-2xl font-medium text-slate-200',
    };
@endphp

<div
    class="min-h-screen bg-[#070B12] text-[#F8FAFC] flex flex-col"
    @if($pollSeconds > 0) wire:poll.{{ $pollSeconds }}s @endif
    x-data="{
        activeTab: '{{ $tab }}',
        audioOn: false,
        toggleAudio() {
            this.audioOn = !this.audioOn;
            if (this.audioOn && 'speechSynthesis' in window) {
                const u = new SpeechSynthesisUtterance('Audio commentary enabled');
                u.rate = 1.05;
                window.speechSynthesis.speak(u);
            } else if ('speechSynthesis' in window) {
                window.speechSynthesis.cancel();
            }
        }
    }"
>
    <x-header />

    <main class="flex-1 w-full max-w-3xl mx-auto px-3 sm:px-5 py-3.5 pb-24 sm:pb-12 space-y-3">
        <!-- Top Breadcrumb -->
        <div class="flex items-center justify-between gap-2 text-xs text-slate-400">
            <a href="{{ route('home') }}" wire:navigate class="inline-flex items-center gap-1 hover:text-amber-400 transition">
                <span>←</span>
                <span>Live Scores</span>
            </a>
            <span class="truncate text-slate-400">{{ $seriesName }}</span>
        </div>

        <!-- 1. MATCH SCREEN BOX -->
        <section class="rounded-2xl bg-[#111B2B] border {{ $isNoBall ? 'border-amber-400 animate-pulse' : 'border-[#253248]' }} p-3.5 sm:p-4 shadow-lg flex flex-col justify-between min-h-[156px]">
            <!-- Top Row: Left Audio Toggle | Right Live Indicator (12px, 2px green blinking dot) -->
            <div class="flex items-center justify-between gap-2">
                <button
                    type="button"
                    @click="toggleAudio()"
                    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-900/80 border border-slate-700/70 text-xs text-slate-300 hover:text-white transition"
                    :aria-pressed="audioOn.toString()"
                >
                    <span x-text="audioOn ? '🔊' : '🔇'">🔇</span>
                    <span x-text="audioOn ? 'Audio On' : 'Audio Off'">Audio Off</span>
                </button>

                @if($isLive)
                    <div class="inline-flex items-center gap-1.5 text-xs font-normal text-emerald-400">
                        <span class="w-[2px] h-[2px] rounded-full bg-emerald-400 animate-ping"></span>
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
                @elseif($isFinished && $statusNote !== '')
                    <div class="text-sm font-medium text-emerald-400 px-2">{{ $statusNote }}</div>
                @else
                    <div class="{{ $centerBallClass }}">
                        {{ $lastBallLabel }}
                    </div>
                @endif
            </div>

            <!-- Bottom: Team 1 Score & Team 2 Score (only Team 1 if Team 2 hasn't started) -->
            <div class="flex items-center justify-between gap-3 pt-2.5 border-t border-slate-800/80 text-xs sm:text-sm">
                <div class="font-mono text-slate-100 truncate">
                    <span class="text-amber-400 font-medium">{{ $teamAShort }}</span>
                    <span class="ml-1">{{ $scoreA !== '' ? $scoreA : ($isUpcoming ? 'Yet to bat' : '-') }}</span>
                </div>
                @if($scoreB !== '')
                    <div class="font-mono text-slate-100 truncate text-right">
                        <span class="text-cyan-400 font-medium">{{ $teamBShort }}</span>
                        <span class="ml-1">{{ $scoreB }}</span>
                    </div>
                @endif
            </div>
        </section>

        <!-- 2. RECENT BALLS SLIDER (Max 24 Balls) -->
        @if(!empty($recentBalls))
            <section class="rounded-xl bg-[#111B2B] border border-[#253248] px-3 py-2.5">
                <div class="flex items-center gap-1.5 overflow-x-auto scrollbar-thin pb-0.5">
                    @foreach(array_slice($recentBalls, 0, 24) as $ball)
                        @php
                            $label = is_array($ball)
                                ? trim((string) ($ball['label'] ?? $ball['value'] ?? $ball['run'] ?? $ball['runs'] ?? '•'))
                                : trim((string) $ball);
                            $upper = strtoupper($label);
                            $pillClass = match (true) {
                                str_contains($upper, 'W') => 'bg-rose-600 text-white border-rose-500',
                                $upper === '6' => 'bg-emerald-600 text-white border-emerald-500',
                                $upper === '4' => 'bg-blue-600 text-white border-blue-500',
                                $upper === '0' || $upper === '•' || $upper === '' => 'bg-slate-800 text-slate-400 border-slate-700',
                                default => 'bg-slate-800 text-amber-300 border-slate-700',
                            };
                        @endphp
                        <span class="w-7 h-7 rounded-full border flex items-center justify-center text-[11px] font-mono font-medium shrink-0 {{ $pillClass }}">
                            {{ $label !== '' ? $label : '•' }}
                        </span>
                    @endforeach
                </div>
            </section>
        @endif

        <!-- 3. INNINGS CONTEXT LINE (2nd Innings Run Needed / Over Pending OR 1st Innings Predicted Score) -->
        @if($isLive && $isSecondInnings && ($runNeeded !== null || $overPending !== null))
            <section class="rounded-xl bg-[#111B2B] border border-[#253248] px-3.5 py-2.5 flex items-center justify-between text-xs text-slate-200">
                <span>Run needed <span class="font-mono text-amber-400 font-medium">{{ $runNeeded ?? '-' }}</span></span>
                <span>Over pending <span class="font-mono text-cyan-400 font-medium">{{ $overPending ?? '-' }}</span></span>
            </section>
        @elseif($isLive && !$isSecondInnings && $predicted8 !== null && $predicted9 !== null)
            <section class="rounded-xl bg-[#111B2B] border border-[#253248] px-3.5 py-2.5 text-xs text-slate-300">
                Predicted score - <span class="font-mono text-amber-400">{{ $predicted8 }} (8 rpo), {{ $predicted9 }} (9 rpo)</span> run per over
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

        <!-- 5. WIN % & MATCH ODDS (Hidden completely if neither is available — never show 50%) -->
        @if($hasWinProb || $hasOdds)
            <section class="rounded-2xl bg-[#111B2B] border border-[#253248] p-3.5 space-y-2.5 text-xs">
                @if($hasWinProb)
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between text-xs">
                            <span class="text-amber-400">{{ $teamAShort }} <span class="font-mono">{{ $winPctA }}%</span></span>
                            <span class="text-slate-400">Win %</span>
                            <span class="text-cyan-400"><span class="font-mono">{{ $winPctB }}%</span> {{ $teamBShort }}</span>
                        </div>
                        <div class="h-2 w-full rounded-full bg-slate-900 overflow-hidden flex border border-slate-800">
                            <div class="h-full bg-amber-400 transition-all duration-500" style="width: {{ $winPctA }}%;"></div>
                            <div class="h-full bg-cyan-400 transition-all duration-500" style="width: {{ $winPctB }}%;"></div>
                        </div>
                    </div>
                @endif

                @if($hasOdds)
                    <div class="flex items-center justify-between gap-2 {{ $hasWinProb ? 'pt-2 border-t border-slate-800/80' : '' }}">
                        <span class="text-slate-300">{{ $favTeam !== '' ? $favTeam . ' Odds' : 'Match Odds' }}</span>
                        <div class="flex items-center gap-2">
                            <span class="px-2.5 py-1 rounded-lg bg-sky-600/20 border border-sky-500/40 text-sky-300 font-mono text-xs min-w-[48px] text-center">{{ $minRate }}</span>
                            <span class="px-2.5 py-1 rounded-lg bg-rose-600/20 border border-rose-500/40 text-rose-300 font-mono text-xs min-w-[48px] text-center">{{ $maxRate }}</span>
                        </div>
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
                <button
                    type="button"
                    @click="activeTab = '{{ $tKey }}'"
                    wire:click="setTab('{{ $tKey }}')"
                    :class="activeTab === '{{ $tKey }}' ? 'bg-amber-500 text-slate-950 font-medium' : 'text-slate-300 hover:text-white'"
                    class="py-2 px-1.5 rounded-lg text-[11px] sm:text-xs transition text-center truncate"
                >
                    {{ $tLabel }}
                </button>
            @endforeach
        </nav>

        <!-- TAB CONTENT -->
        <section class="rounded-2xl bg-[#111B2B] border border-[#253248] p-3.5 sm:p-4 text-xs">
            <!-- Commentary Tab -->
            <div x-show="activeTab === 'commentary'" class="space-y-2">
                @if($isFinished && empty($commentaryData))
                    <p class="text-slate-400">Commentary is archived for completed matches.</p>
                @elseif(empty($commentaryData))
                    <p class="text-slate-400">Ball-by-ball commentary will appear once play begins.</p>
                @else
                    <div class="space-y-2 max-h-[460px] overflow-y-auto pr-1">
                        @foreach(array_slice($commentaryData, 0, 30) as $comm)
                            @php
                                if (!is_array($comm)) continue;
                                $cOver = $comm['over'] ?? $comm['ball'] ?? '';
                                $cText = trim((string) ($comm['commentary'] ?? $comm['comm'] ?? $comm['text'] ?? ''));
                                $cRun = trim((string) ($comm['runs'] ?? $comm['run'] ?? $comm['event'] ?? ''));
                                if ($cText === '' && $cOver === '') continue;
                            @endphp
                            <div class="flex items-start gap-2 bg-slate-950/60 border border-slate-800/70 rounded-xl p-2.5">
                                @if($cOver !== '')
                                    <span class="px-2 py-0.5 rounded bg-slate-800 text-amber-400 font-mono text-[11px] shrink-0">{{ $cOver }}</span>
                                @endif
                                @if($cRun !== '')
                                    <span class="px-1.5 py-0.5 rounded bg-slate-800 text-white font-mono text-[11px] shrink-0">{{ $cRun }}</span>
                                @endif
                                <p class="text-slate-300 leading-relaxed">{{ $cText }}</p>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <!-- Scorecard Tab -->
            <div x-show="activeTab === 'scorecard'" class="space-y-4">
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
                            <div class="overflow-x-auto">
                                <table class="w-full text-left text-xs">
                                    <thead>
                                        <tr class="text-slate-400 border-b border-slate-800 text-[11px]">
                                            <th class="pb-1.5 font-normal">Batter</th>
                                            <th class="pb-1.5 text-right font-normal">R</th>
                                            <th class="pb-1.5 text-right font-normal">B</th>
                                            <th class="pb-1.5 text-right font-normal">4s</th>
                                            <th class="pb-1.5 text-right font-normal">6s</th>
                                            <th class="pb-1.5 text-right font-normal">SR</th>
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
                                                        <td class="py-1.5 pr-2">
                                                            <div class="text-slate-100 font-medium">{{ $batName }}</div>
                                                            @if($batStatus !== '')
                                                                <div class="text-[10px] text-slate-500">{{ $batStatus }}</div>
                                                            @endif
                                                        </td>
                                                        <td class="py-1.5 text-right font-mono text-amber-400">{{ $bat['runs'] ?? $bat['run'] ?? $bat['r'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-300">{{ $bat['balls'] ?? $bat['ball'] ?? $bat['b'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bat['fours'] ?? $bat['4s'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bat['sixes'] ?? $bat['6s'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bat['strike_rate'] ?? $bat['sr'] ?? '-' }}</td>
                                                    </tr>
                                                @endif
                                            @endif
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        @if(!empty($inBowlers) && is_array($inBowlers))
                            <div class="overflow-x-auto pt-2 border-t border-slate-800/70">
                                <table class="w-full text-left text-xs">
                                    <thead>
                                        <tr class="text-slate-400 border-b border-slate-800 text-[11px]">
                                            <th class="pb-1.5 font-normal">Bowler</th>
                                            <th class="pb-1.5 text-right font-normal">O</th>
                                            <th class="pb-1.5 text-right font-normal">M</th>
                                            <th class="pb-1.5 text-right font-normal">R</th>
                                            <th class="pb-1.5 text-right font-normal">W</th>
                                            <th class="pb-1.5 text-right font-normal">ER</th>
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
                                                        <td class="py-1.5 pr-2 text-slate-100 font-medium">{{ $bowlName }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-300">{{ $bowl['overs'] ?? $bowl['over'] ?? $bowl['o'] ?? '0' }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bowl['maidens'] ?? $bowl['maiden'] ?? $bowl['m'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-300">{{ $bowl['runs'] ?? $bowl['run'] ?? $bowl['r'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-cyan-400">{{ $bowl['wickets'] ?? $bowl['wicket'] ?? $bowl['w'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bowl['economy'] ?? $bowl['eco'] ?? $bowl['er'] ?? '-' }}</td>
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
            <div x-show="activeTab === 'info'">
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
            <div x-show="activeTab === 'pointstable'">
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
        </section>
    </main>

    <x-footer />
    <x-bottom-nav />
</div>
