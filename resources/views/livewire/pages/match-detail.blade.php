@php
    $seriesName = trim((string) ($match['series_name'] ?? $match['series'] ?? 'Cricket Match'));
    $matchDesc = trim((string) ($match['match_desc'] ?? $match['matchs'] ?? $match['format'] ?? ''));
    $teamAImg = $match['team_a_img'] ?? $match['team_a_flag'] ?? $match['team1_flag'] ?? '';
    $teamBImg = $match['team_b_img'] ?? $match['team_b_flag'] ?? $match['team2_flag'] ?? '';
    $scoreA = trim((string) ($match['score_a'] ?? $match['team_a_scores'] ?? ''));
    $scoreB = trim((string) ($match['score_b'] ?? $match['team_b_scores'] ?? ''));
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
@endphp

<div
    class="min-h-screen bg-[#070B12] text-[#F8FAFC] flex flex-col"
    @if($pollSeconds > 0) wire:poll.{{ $pollSeconds }}s @endif
    x-data="{
        activeSection: '{{ $tab }}',
        openCommentary: {{ $tab === 'commentary' ? 'true' : 'false' }},
        openScorecard: {{ $tab === 'scorecard' ? 'true' : 'false' }},
        openInfo: {{ $tab === 'info' ? 'true' : 'false' }},
        selectSection(sec) {
            this.activeSection = sec;
            if (sec === 'commentary') this.openCommentary = true;
            if (sec === 'scorecard') this.openScorecard = true;
            if (sec === 'info') this.openInfo = true;
        }
    }"
>
    <x-header />

    <main class="flex-1 w-full max-w-3xl mx-auto px-3 sm:px-5 py-4 pb-24 sm:pb-12 space-y-3.5">
        <!-- Breadcrumb + Status Bar -->
        <div class="flex items-center justify-between gap-2 text-[11px] text-slate-400">
            <a href="{{ route('home') }}" wire:navigate class="inline-flex items-center gap-1 hover:text-amber-400 transition font-semibold">
                <span>←</span>
                <span>Live Scores</span>
            </a>
            <div class="flex items-center gap-2 min-w-0">
                <span class="truncate text-slate-400 font-medium">{{ $seriesName }}</span>
                @if($isLive)
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-rose-500/15 border border-rose-500/35 text-rose-400 text-[10px] font-black uppercase shrink-0">
                        <span class="w-1.5 h-1.5 rounded-full bg-rose-500 animate-ping"></span>
                        LIVE
                    </span>
                @elseif($isFinished)
                    <span class="px-2 py-0.5 rounded-full bg-emerald-500/15 border border-emerald-500/30 text-emerald-400 text-[10px] font-black uppercase shrink-0">
                        FINISHED
                    </span>
                @else
                    <span class="px-2 py-0.5 rounded-full bg-amber-500/15 border border-amber-500/30 text-amber-400 text-[10px] font-black uppercase shrink-0">
                        UPCOMING
                    </span>
                @endif
            </div>
        </div>

        <!-- 1. Hero Scoreboard Card -->
        <section class="rounded-2xl bg-gradient-to-b from-[#111B2B] to-[#0D1422] border border-[#253248] p-4 shadow-xl space-y-3.5">
            <div class="flex items-center justify-between gap-2">
                <h1 class="text-xs sm:text-sm font-extrabold text-white truncate">
                    {{ $teamAName }} vs {{ $teamBName }}
                    @if($matchDesc !== '')
                        <span class="text-slate-400 font-semibold">• {{ $matchDesc }}</span>
                    @endif
                </h1>
                <span class="px-2 py-0.5 rounded bg-slate-800 border border-slate-700 text-[10px] font-bold text-amber-400 shrink-0">
                    {{ $formatLabel }}
                </span>
            </div>

            <!-- Teams & Scores -->
            <div class="space-y-2.5">
                <!-- Team A -->
                <div class="flex items-center justify-between gap-3 bg-slate-950/50 rounded-xl px-3 py-2.5 border border-slate-800/70">
                    <div class="flex items-center gap-2.5 min-w-0">
                        <div class="w-8 h-8 rounded-full bg-slate-900 border border-slate-700 flex items-center justify-center overflow-hidden shrink-0">
                            @if($teamAImg !== '')
                                <img src="{{ $teamAImg }}" alt="{{ $teamAName }}" class="w-full h-full object-cover" onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';" />
                                <span style="display:none" class="text-[10px] font-black text-amber-400 font-mono">{{ strtoupper(substr($teamAShort, 0, 3)) }}</span>
                            @else
                                <span class="text-[10px] font-black text-amber-400 font-mono">{{ strtoupper(substr($teamAShort, 0, 3)) }}</span>
                            @endif
                        </div>
                        <div class="min-w-0">
                            <div class="text-xs sm:text-sm font-extrabold text-white truncate">{{ $teamAName }}</div>
                            <div class="text-[10px] text-slate-400 font-mono">{{ $teamAShort }}</div>
                        </div>
                    </div>
                    <div class="text-right font-mono font-black text-sm sm:text-base text-amber-400 shrink-0">
                        {{ $scoreA !== '' ? $scoreA : ($isUpcoming ? 'Yet to bat' : '-') }}
                    </div>
                </div>

                <!-- Team B -->
                <div class="flex items-center justify-between gap-3 bg-slate-950/50 rounded-xl px-3 py-2.5 border border-slate-800/70">
                    <div class="flex items-center gap-2.5 min-w-0">
                        <div class="w-8 h-8 rounded-full bg-slate-900 border border-slate-700 flex items-center justify-center overflow-hidden shrink-0">
                            @if($teamBImg !== '')
                                <img src="{{ $teamBImg }}" alt="{{ $teamBName }}" class="w-full h-full object-cover" onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';" />
                                <span style="display:none" class="text-[10px] font-black text-cyan-400 font-mono">{{ strtoupper(substr($teamBShort, 0, 3)) }}</span>
                            @else
                                <span class="text-[10px] font-black text-cyan-400 font-mono">{{ strtoupper(substr($teamBShort, 0, 3)) }}</span>
                            @endif
                        </div>
                        <div class="min-w-0">
                            <div class="text-xs sm:text-sm font-extrabold text-white truncate">{{ $teamBName }}</div>
                            <div class="text-[10px] text-slate-400 font-mono">{{ $teamBShort }}</div>
                        </div>
                    </div>
                    <div class="text-right font-mono font-black text-sm sm:text-base text-cyan-400 shrink-0">
                        {{ $scoreB !== '' ? $scoreB : ($isUpcoming ? 'Yet to bat' : '-') }}
                    </div>
                </div>
            </div>

            @if($statusNote !== '' || $tossText !== '')
                <div class="rounded-xl bg-amber-500/10 border border-amber-500/25 px-3 py-2 text-[11px] sm:text-xs font-semibold text-amber-300 flex flex-col gap-0.5">
                    @if($statusNote !== '')
                        <span>{{ $statusNote }}</span>
                    @endif
                    @if($tossText !== '' && $tossText !== $statusNote)
                        <span class="text-slate-300 text-[11px]">🪙 {{ $tossText }}</span>
                    @endif
                </div>
            @endif

            <!-- Live Batters & Bowlers (when live and present) -->
            @if($isLive && (!empty($liveBatters) || !empty($liveBowlers)))
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-1 border-t border-slate-800/80 text-[11px]">
                    @if(!empty($liveBatters))
                        <div class="bg-slate-950/60 rounded-xl p-2.5 border border-slate-800/60 space-y-1">
                            <div class="text-[10px] font-bold uppercase tracking-wider text-amber-400">Batters</div>
                            @foreach($liveBatters as $batter)
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-slate-100 font-semibold truncate">{{ $batter['name'] ?? 'Batter' }}</span>
                                    <span class="font-mono text-amber-300 shrink-0">{{ $batter['runs'] ?? $batter['run'] ?? 0 }} ({{ $batter['balls'] ?? $batter['ball'] ?? 0 }})</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                    @if(!empty($liveBowlers))
                        <div class="bg-slate-950/60 rounded-xl p-2.5 border border-slate-800/60 space-y-1">
                            <div class="text-[10px] font-bold uppercase tracking-wider text-cyan-400">Bowler</div>
                            @foreach($liveBowlers as $bowler)
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-slate-100 font-semibold truncate">{{ $bowler['name'] ?? 'Bowler' }}</span>
                                    <span class="font-mono text-cyan-300 shrink-0">{{ $bowler['wickets'] }}-{{ $bowler['runs'] }} ({{ $bowler['overs'] }})</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endif
        </section>

        <!-- 2. Win % & Match Odds Card -->
        <section class="rounded-2xl bg-[#111B2B] border border-[#253248] p-4 shadow-lg space-y-3">
            <div class="flex items-center justify-between">
                <h2 class="text-[11px] font-black uppercase tracking-wider text-amber-400">Win Probability &amp; Match Odds</h2>
                @if($favTeam !== '')
                    <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-500/15 border border-amber-500/30 text-amber-300">
                        Fav: {{ $favTeam }}
                    </span>
                @endif
            </div>

            <!-- Win % Bar -->
            <div class="space-y-1.5">
                <div class="flex items-center justify-between text-xs font-bold">
                    <span class="text-amber-400">{{ $teamAShort }} <span class="font-mono">{{ $winPctA }}%</span></span>
                    <span class="text-[10px] uppercase tracking-wider text-slate-400">Win %</span>
                    <span class="text-cyan-400"><span class="font-mono">{{ $winPctB }}%</span> {{ $teamBShort }}</span>
                </div>
                <div class="h-2.5 w-full rounded-full bg-slate-900 overflow-hidden flex border border-slate-800">
                    <div class="h-full bg-gradient-to-r from-amber-500 to-amber-400 transition-all duration-500" style="width: {{ $winPctA }}%;"></div>
                    <div class="h-full bg-gradient-to-r from-cyan-500 to-cyan-400 transition-all duration-500" style="width: {{ $winPctB }}%;"></div>
                </div>
            </div>

            <!-- Match Odds -->
            <div class="flex items-center justify-between gap-2 pt-2 border-t border-slate-800/80">
                <span class="text-xs font-semibold text-slate-300">
                    {{ $hasOdds && $favTeam !== '' ? $favTeam . ' Market Rate' : 'Match Odds' }}
                </span>
                @if($hasOdds)
                    <div class="flex items-center gap-2">
                        <div class="px-3 py-1.5 rounded-lg bg-sky-600/20 border border-sky-500/40 text-sky-300 font-mono font-black text-xs min-w-[54px] text-center" title="Back / Min Rate">
                            {{ $minRate }}
                        </div>
                        <div class="px-3 py-1.5 rounded-lg bg-rose-600/20 border border-rose-500/40 text-rose-300 font-mono font-black text-xs min-w-[54px] text-center" title="Lay / Max Rate">
                            {{ $maxRate }}
                        </div>
                    </div>
                @else
                    <span class="text-[11px] text-slate-500 font-medium">Odds not available</span>
                @endif
            </div>
        </section>

        <!-- 3. Session Section (ONLY rendered when session is available) -->
        @if($hasValidSession)
            <section class="rounded-2xl bg-[#111B2B] border border-emerald-500/25 p-4 shadow-lg flex items-center justify-between gap-3">
                <div>
                    <span class="text-[10px] font-black uppercase tracking-wider text-emerald-400 block">Live Session</span>
                    <span class="text-sm font-extrabold text-white">{{ $sessionOver }} Over Runs</span>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <div class="text-center">
                        <span class="block text-[9px] uppercase font-bold text-rose-400 mb-0.5">No</span>
                        <div class="bg-rose-600 text-white font-mono font-black text-xs px-3 py-1.5 rounded-lg min-w-[54px] text-center">
                            {{ $sessionMin }}
                        </div>
                    </div>
                    <div class="text-center">
                        <span class="block text-[9px] uppercase font-bold text-emerald-400 mb-0.5">Yes</span>
                        <div class="bg-emerald-600 text-white font-mono font-black text-xs px-3 py-1.5 rounded-lg min-w-[54px] text-center">
                            {{ $sessionMax }}
                        </div>
                    </div>
                </div>
            </section>
        @endif

        <!-- 4. Quick Tab Pills (Syncs URL & Expands Collapsible Section) -->
        <div class="grid grid-cols-3 gap-2">
            <button
                type="button"
                @click="selectSection('commentary')"
                wire:click="setTab('commentary')"
                :class="activeSection === 'commentary' ? 'bg-amber-500 text-slate-950 border-amber-400' : 'bg-[#111B2B] text-slate-300 border-[#253248] hover:border-slate-600'"
                class="min-h-[42px] rounded-xl border text-xs font-black uppercase tracking-wider transition"
            >
                Commentary
            </button>
            <button
                type="button"
                @click="selectSection('scorecard')"
                wire:click="setTab('scorecard')"
                :class="activeSection === 'scorecard' ? 'bg-amber-500 text-slate-950 border-amber-400' : 'bg-[#111B2B] text-slate-300 border-[#253248] hover:border-slate-600'"
                class="min-h-[42px] rounded-xl border text-xs font-black uppercase tracking-wider transition"
            >
                Scorecard
            </button>
            <button
                type="button"
                @click="selectSection('info')"
                wire:click="setTab('info')"
                :class="activeSection === 'info' ? 'bg-amber-500 text-slate-950 border-amber-400' : 'bg-[#111B2B] text-slate-300 border-[#253248] hover:border-slate-600'"
                class="min-h-[42px] rounded-xl border text-xs font-black uppercase tracking-wider transition"
            >
                Info
            </button>
        </div>

        <!-- 5. Collapsible Tabs: Commentary, Scorecard, Info -->
        <div class="space-y-3">
            <!-- Collapsible: Commentary -->
            <section class="rounded-2xl bg-[#111B2B] border border-[#253248] overflow-hidden shadow-lg">
                <button
                    type="button"
                    @click="openCommentary = !openCommentary; if (openCommentary) { activeSection = 'commentary'; $wire.setTab('commentary'); }"
                    class="w-full px-4 py-3.5 flex items-center justify-between text-left hover:bg-white/[0.02] transition"
                >
                    <div class="flex items-center gap-2">
                        <span class="text-sm">🎙️</span>
                        <span class="text-xs sm:text-sm font-extrabold uppercase tracking-wider text-white">Commentary</span>
                    </div>
                    <span class="text-xs text-amber-400 font-bold" x-text="openCommentary ? '▲ Hide' : '▼ Show'">▼ Show</span>
                </button>
                <div x-show="openCommentary" x-collapse class="border-t border-slate-800/80 p-4 space-y-2.5">
                    @if($isFinished && empty($commentaryData))
                        <p class="text-xs text-slate-400">Commentary is archived for completed matches.</p>
                    @elseif(empty($commentaryData))
                        <p class="text-xs text-slate-400">Ball-by-ball commentary will appear once play begins.</p>
                    @else
                        <div class="space-y-2.5 max-h-[420px] overflow-y-auto pr-1">
                            @foreach(array_slice($commentaryData, 0, 30) as $comm)
                                @php
                                    if (!is_array($comm)) continue;
                                    $cOver = $comm['over'] ?? $comm['ball'] ?? '';
                                    $cText = trim((string) ($comm['commentary'] ?? $comm['comm'] ?? $comm['text'] ?? ''));
                                    $cRun = trim((string) ($comm['runs'] ?? $comm['run'] ?? $comm['event'] ?? ''));
                                    if ($cText === '' && $cOver === '') continue;
                                @endphp
                                <div class="flex items-start gap-2.5 text-xs bg-slate-950/60 border border-slate-800/70 rounded-xl p-2.5">
                                    @if($cOver !== '')
                                        <span class="px-2 py-0.5 rounded bg-slate-800 text-amber-400 font-mono font-bold text-[11px] shrink-0">{{ $cOver }}</span>
                                    @endif
                                    @if($cRun !== '')
                                        <span class="px-1.5 py-0.5 rounded bg-slate-800 text-white font-mono font-black text-[11px] shrink-0">{{ $cRun }}</span>
                                    @endif
                                    <p class="text-slate-300 leading-relaxed">{{ $cText }}</p>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>

            <!-- Collapsible: Scorecard -->
            <section class="rounded-2xl bg-[#111B2B] border border-[#253248] overflow-hidden shadow-lg">
                <button
                    type="button"
                    @click="openScorecard = !openScorecard; if (openScorecard) { activeSection = 'scorecard'; $wire.setTab('scorecard'); }"
                    class="w-full px-4 py-3.5 flex items-center justify-between text-left hover:bg-white/[0.02] transition"
                >
                    <div class="flex items-center gap-2">
                        <span class="text-sm">📊</span>
                        <span class="text-xs sm:text-sm font-extrabold uppercase tracking-wider text-white">Scorecard</span>
                    </div>
                    <span class="text-xs text-amber-400 font-bold" x-text="openScorecard ? '▲ Hide' : '▼ Show'">▼ Show</span>
                </button>
                <div x-show="openScorecard" x-collapse class="border-t border-slate-800/80 p-3 sm:p-4 space-y-4">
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
                                <div class="text-xs sm:text-sm font-black text-white">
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
                                    <table class="w-full text-left text-[11px] sm:text-xs">
                                        <thead>
                                            <tr class="text-slate-400 border-b border-slate-800 text-[10px] uppercase">
                                                <th class="pb-1.5">Batter</th>
                                                <th class="pb-1.5 text-right">R</th>
                                                <th class="pb-1.5 text-right">B</th>
                                                <th class="pb-1.5 text-right">4s</th>
                                                <th class="pb-1.5 text-right">6s</th>
                                                <th class="pb-1.5 text-right">SR</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-slate-800/50">
                                            @foreach($inBatsmen as $bat)
                                                @if(is_array($bat))
                                                    <tr>
                                                        <td class="py-1.5 pr-2">
                                                            <div class="font-bold text-slate-100">{{ $bat['name'] ?? $bat['batsman'] ?? 'Batter' }}</div>
                                                            @if(!empty($bat['out_desc'] ?? $bat['dismissal'] ?? ''))
                                                                <div class="text-[10px] text-slate-500">{{ $bat['out_desc'] ?? $bat['dismissal'] }}</div>
                                                            @endif
                                                        </td>
                                                        <td class="py-1.5 text-right font-mono font-bold text-amber-400">{{ $bat['runs'] ?? $bat['run'] ?? $bat['r'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-300">{{ $bat['balls'] ?? $bat['ball'] ?? $bat['b'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bat['fours'] ?? $bat['4s'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bat['sixes'] ?? $bat['6s'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bat['strike_rate'] ?? $bat['sr'] ?? '-' }}</td>
                                                    </tr>
                                                @endif
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif

                            @if(!empty($inBowlers) && is_array($inBowlers))
                                <div class="overflow-x-auto pt-2 border-t border-slate-800/70">
                                    <table class="w-full text-left text-[11px] sm:text-xs">
                                        <thead>
                                            <tr class="text-slate-400 border-b border-slate-800 text-[10px] uppercase">
                                                <th class="pb-1.5">Bowler</th>
                                                <th class="pb-1.5 text-right">O</th>
                                                <th class="pb-1.5 text-right">M</th>
                                                <th class="pb-1.5 text-right">R</th>
                                                <th class="pb-1.5 text-right">W</th>
                                                <th class="pb-1.5 text-right">ER</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-slate-800/50">
                                            @foreach($inBowlers as $bowl)
                                                @if(is_array($bowl))
                                                    <tr>
                                                        <td class="py-1.5 pr-2 font-bold text-slate-100">{{ $bowl['name'] ?? $bowl['bowler'] ?? 'Bowler' }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-300">{{ $bowl['overs'] ?? $bowl['over'] ?? $bowl['o'] ?? '0' }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bowl['maidens'] ?? $bowl['maiden'] ?? $bowl['m'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-300">{{ $bowl['runs'] ?? $bowl['run'] ?? $bowl['r'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono font-bold text-cyan-400">{{ $bowl['wickets'] ?? $bowl['wicket'] ?? $bowl['w'] ?? 0 }}</td>
                                                        <td class="py-1.5 text-right font-mono text-slate-400">{{ $bowl['economy'] ?? $bowl['eco'] ?? '-' }}</td>
                                                    </tr>
                                                @endif
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    @empty
                        <p class="text-xs text-slate-400">Scorecard is not available yet for this match.</p>
                    @endforelse
                </div>
            </section>

            <!-- Collapsible: Info -->
            <section class="rounded-2xl bg-[#111B2B] border border-[#253248] overflow-hidden shadow-lg">
                <button
                    type="button"
                    @click="openInfo = !openInfo; if (openInfo) { activeSection = 'info'; $wire.setTab('info'); }"
                    class="w-full px-4 py-3.5 flex items-center justify-between text-left hover:bg-white/[0.02] transition"
                >
                    <div class="flex items-center gap-2">
                        <span class="text-sm">ℹ️</span>
                        <span class="text-xs sm:text-sm font-extrabold uppercase tracking-wider text-white">Match Info</span>
                    </div>
                    <span class="text-xs text-amber-400 font-bold" x-text="openInfo ? '▲ Hide' : '▼ Show'">▼ Show</span>
                </button>
                <div x-show="openInfo" x-collapse class="border-t border-slate-800/80 p-4">
                    <dl class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                        <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                            <dt class="text-[10px] uppercase font-bold text-slate-500">Match</dt>
                            <dd class="text-slate-100 font-semibold mt-0.5">{{ $teamAName }} vs {{ $teamBName }}</dd>
                        </div>
                        <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                            <dt class="text-[10px] uppercase font-bold text-slate-500">Series</dt>
                            <dd class="text-slate-100 font-semibold mt-0.5">{{ $seriesName }}</dd>
                        </div>
                        <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                            <dt class="text-[10px] uppercase font-bold text-slate-500">Format</dt>
                            <dd class="text-slate-100 font-semibold mt-0.5">{{ $formatLabel }}</dd>
                        </div>
                        @if($scheduledText !== '')
                            <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                                <dt class="text-[10px] uppercase font-bold text-slate-500">Date &amp; Time (IST)</dt>
                                <dd class="text-slate-100 font-semibold mt-0.5">{{ $scheduledText }}</dd>
                            </div>
                        @endif
                        @if($tossText !== '')
                            <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                                <dt class="text-[10px] uppercase font-bold text-slate-500">Toss</dt>
                                <dd class="text-slate-100 font-semibold mt-0.5">{{ $tossText }}</dd>
                            </div>
                        @endif
                        @if($venueText !== '')
                            <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                                <dt class="text-[10px] uppercase font-bold text-slate-500">Venue</dt>
                                <dd class="text-slate-100 font-semibold mt-0.5">{{ $venueText }}</dd>
                            </div>
                        @endif
                        @if($umpiresText !== '')
                            <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                                <dt class="text-[10px] uppercase font-bold text-slate-500">Umpires</dt>
                                <dd class="text-slate-100 font-semibold mt-0.5">{{ $umpiresText }}</dd>
                            </div>
                        @endif
                        @if($refereeText !== '')
                            <div class="bg-slate-950/60 rounded-xl p-3 border border-slate-800/70">
                                <dt class="text-[10px] uppercase font-bold text-slate-500">Match Referee</dt>
                                <dd class="text-slate-100 font-semibold mt-0.5">{{ $refereeText }}</dd>
                            </div>
                        @endif
                    </dl>
                </div>
            </section>
        </div>

        <!-- 6. Recent Balls Strip -->
        <section class="rounded-2xl bg-[#111B2B] border border-[#253248] p-4 shadow-lg space-y-2.5">
            <div class="flex items-center justify-between">
                <h2 class="text-[11px] font-black uppercase tracking-wider text-amber-400">Recent Balls</h2>
                <span class="text-[10px] text-slate-400 font-medium">Latest deliveries</span>
            </div>
            @if(!empty($recentBalls))
                <div class="flex items-center gap-1.5 overflow-x-auto pb-1">
                    @foreach($recentBalls as $ball)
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
                                default => 'bg-amber-500/20 text-amber-300 border-amber-500/40',
                            };
                        @endphp
                        <span class="w-8 h-8 rounded-full border flex items-center justify-center text-xs font-mono font-black shrink-0 {{ $pillClass }}">
                            {{ $label !== '' ? $label : '•' }}
                        </span>
                    @endforeach
                </div>
            @else
                <p class="text-xs text-slate-500">Waiting for recent ball-by-ball deliveries...</p>
            @endif
        </section>
    </main>

    <x-footer />
    <x-bottom-nav />
</div>
