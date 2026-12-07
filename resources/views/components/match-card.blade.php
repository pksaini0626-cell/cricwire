@props(['match', 'status' => null])

@php
    $matchId = $match['match_id'] ?? $match['id'] ?? null;
    $series = $match['series'] ?? $match['series_name'] ?? 'Cricket Series';
    $matchs = $match['matchs'] ?? $match['match_desc'] ?? $match['match_type'] ?? 'Match';
    $venue = $match['venue'] ?? '';
    
    // Status detection (normalized + derived fallback via CricketLiveApiService)
    $rawStatus = $status ?? $match['match_status'] ?? $match['status'] ?? $match['state'] ?? 'Live';
    $normalizedRawStatus = is_string($rawStatus) ? strtolower(trim($rawStatus)) : '';
    $liveStatusAliases = ['live', 'in progress', 'in_progress', 'inprogress', 'playing', 'innings break', 'innings_break', 'stumps', 'lunch', 'tea', 'drinks'];

    $statusNote = (string) ($match['status_note'] ?? '');
    $resultText = (string) ($match['result'] ?? (str_contains(strtolower($statusNote), 'won') ? $statusNote : ''));
    $normalizedResultText = strtolower(trim($resultText));
    $hasFinishedResult = $normalizedResultText !== '' && !in_array($normalizedResultText, $liveStatusAliases, true);
    $stateStr = strtolower((string) ($match['state'] ?? ''));

    $isFinished = $hasFinishedResult
        || \App\Services\Cricket\CricketLiveApiService::isCompletedMatch($match)
        || in_array($stateStr, ['complete', 'finished', 'completed', 'abandoned'], true)
        || in_array($normalizedRawStatus, ['finished', 'complete', 'completed', 'abandoned'], true);

    $isLive = !$isFinished && (
        (is_string($rawStatus) ? in_array($normalizedRawStatus, $liveStatusAliases, true) : ($rawStatus == 2 || $rawStatus == 1))
        || \App\Services\Cricket\CricketLiveApiService::isLiveMatch($match)
    );

    // Team A details
    $teamAName = $match['team_a'] ?? 'Team A';
    $teamAShort = $match['team_a_short'] ?? \App\Services\Cricket\CricketLiveApiService::generateTeamShort($teamAName);
    $teamAImg = $match['team_a_img'] ?? '';
    $rawScoreA = (string) ($match['score_a'] ?? $match['team_a_scores'] ?? $match['team_a_score'] ?? $match['score'] ?? '');
    $teamAOver = (string) ($match['team_a_over'] ?? $match['over_a'] ?? '');
    $teamAScores = $rawScoreA;
    if (!str_contains($rawScoreA, '&')) {
        if (preg_match('/^(.*?)\s*\(([0-9.]+(?:\s*ov)?)\)$/i', trim($rawScoreA), $mA)) {
            $teamAScores = trim($mA[1]);
            if ($teamAOver === '') {
                $teamAOver = $mA[2];
            }
        }
    }
    $teamAOver = \App\Helpers\CricketMatchFormatter::normalizeOvers(preg_replace('/\s*ov\b/i', '', $teamAOver));
    $teamAScores = \App\Helpers\CricketMatchFormatter::normalizeScoreString($teamAScores);

    // Team B details
    $teamBName = $match['team_b'] ?? 'Team B';
    $teamBShort = $match['team_b_short'] ?? \App\Services\Cricket\CricketLiveApiService::generateTeamShort($teamBName);
    $teamBImg = $match['team_b_img'] ?? '';
    $rawScoreB = (string) ($match['score_b'] ?? $match['team_b_scores'] ?? $match['team_b_score'] ?? '');
    $teamBOver = (string) ($match['team_b_over'] ?? $match['over_b'] ?? '');
    $teamBScores = $rawScoreB;
    if (!str_contains($rawScoreB, '&')) {
        if (preg_match('/^(.*?)\s*\(([0-9.]+(?:\s*ov)?)\)$/i', trim($rawScoreB), $mB)) {
            $teamBScores = trim($mB[1]);
            if ($teamBOver === '') {
                $teamBOver = $mB[2];
            }
        }
    }
    $teamBOver = \App\Helpers\CricketMatchFormatter::normalizeOvers(preg_replace('/\s*ov\b/i', '', $teamBOver));
    $teamBScores = \App\Helpers\CricketMatchFormatter::normalizeScoreString($teamBScores);

    // Requirement & Dates
    $needRunBall = (string) ($match['need_run_ball'] ?? $match['trail_lead'] ?? '');
    $tossState = (isset($match['toss_status'], $match['show_toss_banner'], $match['toss_text']))
        ? [
            'show_toss_banner' => (bool) $match['show_toss_banner'],
            'toss_status' => (string) $match['toss_status'],
            'toss_text' => (string) $match['toss_text'],
        ]
        : app(\App\Services\Cricket\CricketLiveApiService::class)->resolveTossDisplayState($match, $match['facts'] ?? []);

    $showTossBanner = $tossState['show_toss_banner'];
    $tossStatus = $tossState['toss_status'];
    $tossText = $tossState['toss_text'];
    $toss = in_array($tossStatus, ['decided', 'delayed'], true) ? $tossText : (string) ($match['toss'] ?? '');
    $matchTime = (string) ($match['match_time'] ?? '');
    $matchDate = (string) ($match['match_date'] ?? $match['start_time'] ?? '');

    // SEO-Friendly Match Detail URL (Finished matches route directly to scorecard)
    $targetTab = $isFinished ? 'scorecard' : 'live-line';
    $detailUrl = \App\Helpers\CricketSlugHelper::getMatchUrl($match, $targetTab);
    $statusString = $isFinished ? 'finished' : ($isLive ? 'live' : 'upcoming');
    $seriesSlug = \App\Helpers\CricketSlugHelper::makeSeriesSlug($match);
@endphp

<div 
    x-data="{
        matchId: '{{ $matchId }}',
        status: '{{ $statusString }}',
        isPinned: false,
        isSkipped: false,
        teamAScore: '{{ addslashes($teamAScores) }}',
        teamAOver: '{{ addslashes($teamAOver) }}',
        teamBScore: '{{ addslashes($teamBScores) }}',
        teamBOver: '{{ addslashes($teamBOver) }}',
        needRunBall: '{{ addslashes($needRunBall) }}',
        resultText: '{{ addslashes($resultText) }}',
        showTossBanner: {{ $showTossBanner ? 'true' : 'false' }},
        tossStatus: @js($tossStatus),
        tossText: @js($tossText),
        get hasRealScore() {
            const check = (s) => {
                if (!s) return false;
                const l = String(s).trim().toLowerCase();
                if (l === '' || l === 'yet to bat' || l === 'null' || l === '-' || l === '0/0' || l === '0/0 (0)' || l === '0/0 (0.0 ov)') return false;
                return /[1-9]/.test(l);
            };
            return check(this.teamAScore) || check(this.teamBScore);
        },
        get shouldShowTossStrip() {
            return this.showTossBanner && this.status !== 'finished' && !this.hasRealScore && ['pending', 'delayed', 'decided'].includes(this.tossStatus);
        },
        syncPinState() {
            let pinned = [];
            let skipped = [];
            try {
                const rawPinned = JSON.parse(localStorage.getItem('pinned_matches') || '[]');
                pinned = Array.isArray(rawPinned) ? rawPinned.map(id => String(id)) : [];
            } catch (e) { pinned = []; }
            try {
                const rawSkipped = JSON.parse(localStorage.getItem('skipped_matches') || '[]');
                skipped = Array.isArray(rawSkipped) ? rawSkipped.map(id => String(id)) : [];
            } catch (e) { skipped = []; }

            if (['finished', 'completed', 'abandoned'].includes(this.status)) {
                const updated = pinned.filter(id => id !== String(this.matchId));
                if (updated.length !== pinned.length) {
                    localStorage.setItem('pinned_matches', JSON.stringify(updated));
                }
                this.isPinned = false;
            } else {
                this.isPinned = pinned.includes(String(this.matchId));
            }
            this.isSkipped = skipped.includes(String(this.matchId));
        },
        init() {
            this.syncPinState();
            window.addEventListener('match-pin-updated', () => this.syncPinState());
            window.addEventListener('pinned-matches-updated', () => this.syncPinState());

            if (this.status !== 'finished') {
                window.addEventListener('ticker-score-updated', (event) => {
                    if (String(event.detail?.matchId) === String(this.matchId)) {
                        const d = event.detail.data;
                        const rawA = d.team_a_scores ?? d.score_a ?? d.score;
                        const rawB = d.team_b_scores ?? d.score_b;
                        
                        const normOv = (ov) => {
                            if (!ov) return '';
                            const clean = String(ov).replace(/\s*ov/i, '').trim();
                            const m = clean.match(/^(\d+)\.6$/);
                            return m ? String(parseInt(m[1], 10) + 1) : clean;
                        };
                        const normSc = (sc) => {
                            if (!sc) return '';
                            return String(sc).replace(/\((\d+)\.6(\s*ov)?\)/gi, (m, p1, p2) => '(' + (parseInt(p1, 10) + 1) + (p2 || ' ov') + ')');
                        };

                        if (rawA !== undefined) {
                            const strA = normSc(String(rawA));
                            if (!strA.includes('&')) {
                                const matchA = strA.match(/^(.*?)\s*\(([0-9.]+(?:\s*ov)?)\)$/i);
                                if (matchA) {
                                    this.teamAScore = matchA[1].trim();
                                    if (d.team_a_over === undefined) this.teamAOver = normOv(matchA[2]);
                                } else {
                                    this.teamAScore = strA;
                                }
                            } else {
                                this.teamAScore = strA;
                                this.teamAOver = '';
                            }
                        }
                        if (d.team_a_over !== undefined && !String(rawA || '').includes('&')) {
                            this.teamAOver = normOv(d.team_a_over);
                        }

                        if (rawB !== undefined) {
                            const strB = normSc(String(rawB));
                            if (!strB.includes('&')) {
                                const matchB = strB.match(/^(.*?)\s*\(([0-9.]+(?:\s*ov)?)\)$/i);
                                if (matchB) {
                                    this.teamBScore = matchB[1].trim();
                                    if (d.team_b_over === undefined) this.teamBOver = normOv(matchB[2]);
                                } else {
                                    this.teamBScore = strB;
                                }
                            } else {
                                this.teamBScore = strB;
                                this.teamBOver = '';
                            }
                        }
                        if (d.team_b_over !== undefined && !String(rawB || '').includes('&')) {
                            this.teamBOver = normOv(d.team_b_over);
                        }

                        if (d.trail_lead !== undefined && d.trail_lead !== '') {
                            this.needRunBall = d.trail_lead;
                        } else if (d.need_run_ball !== undefined) {
                            this.needRunBall = d.need_run_ball;
                        }
                        if (d.show_toss_banner !== undefined) {
                            this.showTossBanner = Boolean(d.show_toss_banner);
                        }
                        if (d.toss_status !== undefined && !(this.tossStatus === 'decided' && d.toss_status !== 'decided')) {
                            this.tossStatus = String(d.toss_status);
                        }
                        if (d.toss_text !== undefined && d.toss_text !== '' && !(this.tossStatus === 'decided' && d.toss_status !== 'decided')) {
                            this.tossText = String(d.toss_text);
                        } else if (d.toss !== undefined && d.toss !== '') {
                            this.tossText = String(d.toss);
                        }
                        if (d.result !== undefined && d.result !== '') {
                            this.resultText = d.result;
                            this.status = 'finished';
                        } else {
                            const hasRealScore = (s) => {
                                if (!s) return false;
                                const l = String(s).trim().toLowerCase();
                                return l !== '' && l !== 'yet to bat' && l !== 'null' && l !== '0/0' && l !== '0/0 (0)' && /[0-9]/.test(l);
                            };
                            const st = String(d.state ?? d.status ?? '').trim().toLowerCase();
                            if (['complete', 'finished', 'completed', 'abandoned'].includes(st)) {
                                this.status = 'finished';
                            } else if (hasRealScore(this.teamAScore) || hasRealScore(this.teamBScore) || ['live', 'in progress', 'in_progress', 'inprogress', 'playing', 'innings break', 'innings_break', 'stumps', 'lunch', 'tea', 'drinks'].includes(st)) {
                                this.status = 'live';
                            }
                        }
                    }
                });
            }
        },
        togglePin() {
            if (['finished', 'completed', 'abandoned'].includes(this.status)) {
                this.isPinned = false;
                return;
            }
            let pinned = (JSON.parse(localStorage.getItem('pinned_matches') || '[]') || []).map(i => String(i)).filter(Boolean);
            const id = String(this.matchId);
            if (pinned.includes(id)) {
                pinned = pinned.filter(i => i !== id);
                this.isPinned = false;
            } else {
                pinned.push(id);
                this.isPinned = true;
            }
            localStorage.setItem('pinned_matches', JSON.stringify(pinned));
            window.dispatchEvent(new CustomEvent('match-pin-updated'));
            window.dispatchEvent(new CustomEvent('pinned-matches-updated'));
        },
        skipMatch() {
            let skipped = JSON.parse(localStorage.getItem('skipped_matches') || '[]');
            if (!skipped.some(id => String(id) === String(this.matchId))) {
                skipped.push(String(this.matchId));
                localStorage.setItem('skipped_matches', JSON.stringify(skipped));
            }
            this.isSkipped = true;
            window.dispatchEvent(new CustomEvent('match-skip-updated'));
        }
    }"
    x-show="!isSkipped"
    x-cloak
    class="relative group w-full max-w-full min-w-0"
>
    <div 
        role="link"
        tabindex="0"
        @click="window.Livewire?.navigate ? window.Livewire.navigate('{{ $detailUrl }}') : (window.location.href = '{{ $detailUrl }}')"
        @keydown.enter="window.Livewire?.navigate ? window.Livewire.navigate('{{ $detailUrl }}') : (window.location.href = '{{ $detailUrl }}')"
        class="block w-full max-w-full box-border cursor-pointer rounded-2xl bg-[#111B2B] border {{ $isLive ? 'border-amber-500/35 shadow-lg shadow-amber-500/5' : 'border-[#253248]' }} hover:border-amber-500/45 p-3.5 sm:p-4 space-y-2.5 transition-all duration-150 relative overflow-hidden"
        :class="{ 'ring-1 ring-amber-400/50 border-amber-500/45': isPinned }"
    >
        {{-- ───── HEADER ROW: Match Stage · Series · Status · Favorite Star ───── --}}
        <div class="flex items-center justify-between gap-2 min-w-0 pb-2.5 border-b border-slate-800/70">
            {{-- Left: Match stage pill + Series name --}}
            <div class="flex items-center gap-2 min-w-0 flex-1">
                <span class="shrink-0 max-w-[110px] truncate px-2 py-0.5 rounded-md text-[10px] font-extrabold uppercase tracking-wide bg-amber-500/15 text-amber-400 border border-amber-500/30">
                    {{ $matchs }}
                </span>
                <a 
                    href="{{ route('series.detail', ['seriesSlug' => $seriesSlug, 'tab' => 'matches']) }}" 
                    wire:navigate 
                    @click.stop
                    class="min-w-0 flex-1 truncate text-xs font-medium text-slate-400 hover:text-amber-400 transition-colors" 
                    title="{{ $series }}"
                >
                    {{ $series }}
                </a>
            </div>

            {{-- Right: Compact Status Pill + Single Favorite Star --}}
            <div class="flex items-center gap-1.5 shrink-0">
                <span x-show="status === 'live'" @if(!$isLive) x-cloak @endif class="px-2 py-0.5 rounded-full bg-rose-500/15 border border-rose-500/40 text-rose-400 text-[10px] font-black uppercase tracking-wider inline-flex items-center gap-1 shrink-0">
                    <span class="w-1.5 h-1.5 bg-rose-500 rounded-full animate-ping"></span>
                    LIVE
                </span>
                <span x-show="status === 'finished'" @if(!$isFinished) x-cloak @endif class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/15 text-emerald-400 border border-emerald-500/30 shrink-0">
                    Finished
                </span>
                <span x-show="status !== 'live' && status !== 'finished'" @if($isLive || $isFinished) x-cloak @endif class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-slate-800/90 text-amber-300 border border-slate-700/80 shrink-0 whitespace-nowrap">
                    Upcoming
                </span>

                <button 
                    type="button" 
                    @click.prevent.stop="togglePin()" 
                    class="w-7 h-7 rounded-full bg-slate-800/60 hover:bg-slate-800 flex items-center justify-center text-slate-400 hover:text-amber-400 transition shrink-0 active:scale-90"
                    :class="{ 'text-amber-400 bg-amber-500/15 border border-amber-500/30': isPinned }"
                    :title="isPinned ? 'Unpin' : 'Pin to top'"
                    aria-label="Pin Match"
                >
                    <template x-if="isPinned">
                        <svg class="w-3.5 h-3.5 fill-amber-400" viewBox="0 0 20 20"><path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/></svg>
                    </template>
                    <template x-if="!isPinned">
                        <svg class="w-3.5 h-3.5 stroke-current" fill="none" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.197-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.784-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z"/></svg>
                    </template>
                </button>
            </div>
        </div>

        {{-- ───── 2-ROW BROADCAST SCOREBOARD (Hero Score + Full Team Names) ───── --}}
        <div class="space-y-1">
            {{-- Team A Row --}}
            <div class="flex items-center justify-between gap-2.5 min-w-0 py-1">
                <div class="flex items-center gap-2.5 min-w-0 flex-1">
                    @if(!empty($teamAImg))
                        <img src="{{ $teamAImg }}" alt="{{ $teamAName }}" loading="lazy" class="w-7 h-7 sm:w-8 sm:h-8 rounded-full object-cover bg-slate-900 border border-slate-800 shrink-0" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';" />
                        <div style="display:none" class="w-7 h-7 sm:w-8 sm:h-8 rounded-full bg-slate-900 border border-slate-800 text-[10px] font-bold text-amber-400 items-center justify-center shrink-0">
                            {{ substr($teamAShort, 0, 3) }}
                        </div>
                    @else
                        <div class="w-7 h-7 sm:w-8 sm:h-8 rounded-full bg-slate-900 border border-slate-800 text-[10px] font-bold text-amber-400 flex items-center justify-center shrink-0">
                            {{ substr($teamAShort, 0, 3) }}
                        </div>
                    @endif
                    <span class="min-w-0 flex-1 text-xs sm:text-sm font-bold text-slate-100 leading-snug line-clamp-2 break-words" title="{{ $teamAName }}">
                        {{ $teamAName }}
                    </span>
                </div>

                <div class="shrink-0 text-right tabular-nums">
                    <div x-show="teamAScore" class="flex items-baseline justify-end">
                        <span class="text-lg font-black text-white tabular-nums tracking-tight" x-text="teamAScore"></span>
                        <span x-show="teamAOver" class="text-xs font-medium text-slate-400 ml-1" x-text="'(' + teamAOver + ' ov)'"></span>
                    </div>
                    <span x-show="!teamAScore" class="text-xs font-semibold text-slate-500" x-text="status === 'finished' ? '-' : (status === 'live' && teamBScore ? 'Yet to bat' : '-')"></span>
                </div>
            </div>

            {{-- Team B Row --}}
            <div class="flex items-center justify-between gap-2.5 min-w-0 py-1">
                <div class="flex items-center gap-2.5 min-w-0 flex-1">
                    @if(!empty($teamBImg))
                        <img src="{{ $teamBImg }}" alt="{{ $teamBName }}" loading="lazy" class="w-7 h-7 sm:w-8 sm:h-8 rounded-full object-cover bg-slate-900 border border-slate-800 shrink-0" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';" />
                        <div style="display:none" class="w-7 h-7 sm:w-8 sm:h-8 rounded-full bg-slate-900 border border-slate-800 text-[10px] font-bold text-amber-400 items-center justify-center shrink-0">
                            {{ substr($teamBShort, 0, 3) }}
                        </div>
                    @else
                        <div class="w-7 h-7 sm:w-8 sm:h-8 rounded-full bg-slate-900 border border-slate-800 text-[10px] font-bold text-amber-400 flex items-center justify-center shrink-0">
                            {{ substr($teamBShort, 0, 3) }}
                        </div>
                    @endif
                    <span class="min-w-0 flex-1 text-xs sm:text-sm font-bold text-slate-100 leading-snug line-clamp-2 break-words" title="{{ $teamBName }}">
                        {{ $teamBName }}
                    </span>
                </div>

                <div class="shrink-0 text-right tabular-nums">
                    <div x-show="teamBScore" class="flex items-baseline justify-end">
                        <span class="text-lg font-black tabular-nums tracking-tight" :class="status === 'live' ? 'text-amber-400' : 'text-white'" x-text="teamBScore"></span>
                        <span x-show="teamBOver" class="text-xs font-medium text-slate-400 ml-1" x-text="'(' + teamBOver + ' ov)'"></span>
                    </div>
                    <span x-show="!teamBScore" class="text-xs font-semibold text-slate-500" x-text="status === 'finished' ? '-' : (status === 'live' && teamAScore ? 'Yet to bat' : '-')"></span>
                </div>
            </div>
        </div>

        {{-- ───── BOTTOM STATUS STRIP: Result / Requirement / Toss / Venue ───── --}}
        <template x-if="resultText">
            <div class="pt-2.5 mt-2 border-t border-slate-800/70 text-xs text-emerald-400 font-semibold flex items-center gap-1.5">
                <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" /></svg>
                <span class="line-clamp-2" x-text="resultText"></span>
            </div>
        </template>
        <template x-if="!resultText && needRunBall">
            <div class="pt-2.5 mt-2 border-t border-slate-800/70 text-xs font-semibold text-amber-300/90 flex items-center gap-1.5">
                <span class="w-1.5 h-1.5 rounded-full bg-amber-400 animate-pulse shrink-0"></span>
                <span class="line-clamp-2" x-text="needRunBall"></span>
            </div>
        </template>
        @php
            $hasInitialScore = !empty($teamAScores) && !in_array(strtolower(trim($teamAScores)), ['yet to bat', 'null', '-', '0/0', '0/0 (0)'], true)
                || (!empty($teamBScores) && !in_array(strtolower(trim($teamBScores)), ['yet to bat', 'null', '-', '0/0', '0/0 (0)'], true));
            $ssrShowTossStrip = $showTossBanner && !$isFinished && !$hasInitialScore && empty($resultText) && empty($needRunBall) && in_array($tossStatus, ['pending', 'delayed', 'decided'], true);
        @endphp
        <div
            x-show="!resultText && !needRunBall && shouldShowTossStrip"
            @if(!$ssrShowTossStrip) x-cloak @endif
            class="pt-2.5 mt-2 border-t border-slate-800/70 text-xs flex items-center"
        >
            <span
                x-show="tossStatus === 'pending'"
                @if($tossStatus !== 'pending') x-cloak @endif
                class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-md text-[11px] font-semibold bg-amber-500/15 text-amber-300 border border-amber-500/30 max-w-full"
            >
                <span class="w-1.5 h-1.5 rounded-full bg-amber-400 animate-pulse shrink-0"></span>
                <span class="truncate">🪙 Toss is pending</span>
            </span>
            <span
                x-show="tossStatus === 'delayed'"
                @if($tossStatus !== 'delayed') x-cloak @endif
                class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-md text-[11px] font-semibold bg-orange-500/15 text-orange-300 border border-orange-500/30 max-w-full"
            >
                <span class="truncate" x-text="'🌧️ ' + tossText">🌧️ {{ $tossText }}</span>
            </span>
            <span
                x-show="tossStatus === 'decided'"
                @if($tossStatus !== 'decided') x-cloak @endif
                class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-md text-[11px] font-semibold bg-emerald-500/12 text-emerald-300 border border-emerald-500/30 max-w-full"
            >
                <span class="truncate" x-text="'🪙 ' + tossText">🪙 {{ $tossText }}</span>
            </span>
        </div>
        @if(!empty($toss) || !empty($match['status_note']) || !empty($venue))
            <template x-if="!resultText && !needRunBall && !shouldShowTossStrip">
                <div class="pt-2.5 mt-2 border-t border-slate-800/70 text-xs text-slate-400 truncate">
                    @if(!empty($toss))
                        <span class="text-slate-300 font-medium"><span class="text-slate-400 font-normal">Toss:</span> {{ $toss }}</span>
                    @elseif(!empty($match['status_note']) && $match['status_note'] !== $resultText)
                        <span class="text-amber-300/90 font-semibold">{{ $match['status_note'] }}</span>
                    @elseif(!empty($venue))
                        <span class="text-slate-400 flex items-center gap-1.5 truncate">
                            <svg class="w-3 h-3 shrink-0 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z" /></svg>
                            <span class="truncate">{{ $venue }}</span>
                        </span>
                    @endif
                </div>
            </template>
        @endif
    </div>
</div>
