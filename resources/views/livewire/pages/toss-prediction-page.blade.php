<div class="min-h-screen bg-slate-950 text-slate-100 pb-24 md:pb-8 flex flex-col justify-between">
    <div>
        <x-header />

        <main class="max-w-4xl mx-auto w-full px-3 sm:px-6 lg:px-8 py-5 sm:py-8 space-y-6">
            <!-- Top Navigation & Wallet Bar -->
            <div class="flex flex-wrap items-center justify-between gap-3">
                <a
                    href="{{ route('games.index') }}"
                    wire:navigate
                    class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 border border-slate-800 text-xs font-bold text-slate-200 transition"
                >
                    <span>← Back to Games</span>
                </a>

                @if($user)
                    <span class="px-3 py-1.5 rounded-xl text-xs font-mono font-black {{ (int) $user->cric_gems >= 100 ? 'bg-emerald-500/15 text-emerald-300 border border-emerald-500/30' : 'bg-amber-500/15 text-amber-300 border border-amber-500/30' }}">
                        💎 {{ number_format((int) ($user->cric_gems ?? 0)) }} CricGems
                    </span>
                @else
                    <a
                        href="{{ route('google.redirect', ['intended' => '/games/toss-prediction']) }}"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-amber-400 hover:bg-amber-300 text-slate-950 text-xs font-black uppercase tracking-wider transition"
                    >
                        <span>Sign In &amp; Get +500 💎</span>
                        <span>→</span>
                    </a>
                @endif
            </div>

            <!-- Main Toss Prediction Card -->
            <section class="rounded-2xl bg-slate-900/90 border border-slate-800 p-4 sm:p-6 shadow-2xl space-y-6">
                <div class="space-y-1">
                    <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-amber-500/15 border border-amber-500/30 text-amber-300 text-[10px] font-black uppercase tracking-wider">
                        🪙 Solo • 2x Virtual CricGems
                    </div>
                    <h1 class="text-xl sm:text-2xl font-black text-white tracking-tight">
                        Toss Prediction
                    </h1>
                    <p class="text-xs sm:text-sm text-slate-400">
                        Pick an upcoming match, predict the toss winner before the 5-minute pre-match lock, and win 2x CricGems.
                    </p>
                </div>

                @if($tossError)
                    <div class="p-3 rounded-xl bg-rose-500/15 border border-rose-500/30 text-xs text-rose-200 font-semibold">
                        {{ $tossError }}
                    </div>
                @endif
                @if($tossSuccess)
                    <div class="p-3 rounded-xl bg-emerald-500/15 border border-emerald-500/30 text-xs text-emerald-200 font-semibold">
                        {{ $tossSuccess }}
                    </div>
                @endif

                <!-- Step 1: Select Match -->
                <div class="space-y-3">
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                        <label for="toss-match-select" class="text-xs font-black uppercase tracking-wider text-slate-300">
                            Step 1 — Select Match
                        </label>
                        <div class="inline-flex items-center gap-1.5 bg-slate-950 border border-slate-800 rounded-xl p-1 self-start">
                            <button
                                type="button"
                                wire:click="setTossMatchFilter('today')"
                                class="px-3 py-1 rounded-lg text-[11px] font-bold transition {{ $tossMatchFilter === 'today' ? 'bg-amber-400 text-slate-950' : 'text-slate-400 hover:text-white' }}"
                            >
                                Today's Matches
                            </button>
                            <button
                                type="button"
                                wire:click="setTossMatchFilter('top10')"
                                class="px-3 py-1 rounded-lg text-[11px] font-bold transition {{ $tossMatchFilter === 'top10' ? 'bg-amber-400 text-slate-950' : 'text-slate-400 hover:text-white' }}"
                            >
                                Top 10 Upcoming
                            </button>
                        </div>
                    </div>

                    @if(empty($tossMatches))
                        <div class="p-4 rounded-xl bg-slate-950 border border-slate-800 text-xs text-slate-400 text-center">
                            No open upcoming matches found for this filter. Try switching to <strong class="text-amber-300">Top 10 Upcoming</strong>.
                        </div>
                    @else
                        <select
                            id="toss-match-select"
                            wire:model.live="selectedMatchId"
                            class="w-full bg-slate-950 border border-slate-700 focus:border-amber-400 focus:ring-1 focus:ring-amber-400 rounded-xl px-3.5 py-3 text-xs sm:text-sm text-white font-semibold focus:outline-none"
                        >
                            @foreach($tossMatches as $m)
                                @php
                                    $startFormatted = !empty($m['start_time_ist'])
                                        ? \Carbon\Carbon::parse($m['start_time_ist'], 'Asia/Kolkata')->format('M d, h:i A')
                                        : '';
                                @endphp
                                <option value="{{ $m['match_id'] }}">
                                    {{ $m['team_a'] }} vs {{ $m['team_b'] }} • {{ $m['format'] ?? 'Match' }} • {{ $startFormatted }} IST @if(!empty($m['user_prediction']))✓@endif
                                </option>
                            @endforeach
                        </select>

                        @if($selectedMatch)
                            <div
                                x-data="{
                                    locksAt: {{ (int) ($selectedMatch['locks_at_timestamp'] ?? 0) }},
                                    remaining: '',
                                    tick() {
                                        const diff = this.locksAt - Math.floor(Date.now() / 1000);
                                        if (diff <= 0) {
                                            this.remaining = 'Closed';
                                            return;
                                        }
                                        const h = Math.floor(diff / 3600);
                                        const m = Math.floor((diff % 3600) / 60);
                                        const s = diff % 60;
                                        this.remaining = (h > 0 ? h + 'h ' : '') + m + 'm ' + s + 's';
                                    }
                                }"
                                x-init="tick(); setInterval(() => tick(), 1000)"
                                class="flex flex-wrap items-center justify-between gap-2 px-3.5 py-2.5 rounded-xl bg-slate-950 border border-slate-800 text-xs"
                            >
                                <span class="text-slate-300">
                                    Closes at <strong class="text-amber-300">{{ $selectedMatch['locks_at_label'] ?? '' }}</strong>
                                </span>
                                <span class="font-mono font-bold text-emerald-300">
                                    • in <span x-text="remaining"></span>
                                </span>
                            </div>

                            @if(!empty($selectedMatch['user_prediction']))
                                <div class="p-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-xs text-emerald-200">
                                    ✓ You already predicted <strong>{{ $selectedMatch['user_prediction']['predicted_team'] ?? '' }}</strong> for {{ $selectedMatch['user_prediction']['entry_gems'] ?? 0 }} 💎 on this match.
                                </div>
                            @endif
                        @endif
                    @endif
                </div>

                @if($selectedMatch && empty($selectedMatch['user_prediction']))
                    <!-- Step 2: Pick Toss Winner -->
                    <div class="space-y-3">
                        <div class="text-xs font-black uppercase tracking-wider text-slate-300">
                            Step 2 — Pick Toss Winner
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <button
                                type="button"
                                wire:click="selectTossTeam('{{ addslashes($selectedMatch['team_a']) }}')"
                                class="p-4 rounded-xl border text-left transition flex items-center justify-between gap-3 {{ $tossPredictedTeam === $selectedMatch['team_a'] ? 'bg-amber-400/15 border-amber-400 text-white shadow-lg shadow-amber-500/10' : 'bg-slate-950 border-slate-800 hover:border-slate-600 text-slate-200' }}"
                            >
                                <span class="text-sm sm:text-base font-black">🏏 {{ $selectedMatch['team_a'] }}</span>
                                @if($tossPredictedTeam === $selectedMatch['team_a'])
                                    <span class="px-2 py-0.5 rounded-full bg-amber-400 text-slate-950 text-[10px] font-black uppercase">Selected</span>
                                @endif
                            </button>

                            <button
                                type="button"
                                wire:click="selectTossTeam('{{ addslashes($selectedMatch['team_b']) }}')"
                                class="p-4 rounded-xl border text-left transition flex items-center justify-between gap-3 {{ $tossPredictedTeam === $selectedMatch['team_b'] ? 'bg-amber-400/15 border-amber-400 text-white shadow-lg shadow-amber-500/10' : 'bg-slate-950 border-slate-800 hover:border-slate-600 text-slate-200' }}"
                            >
                                <span class="text-sm sm:text-base font-black">🏏 {{ $selectedMatch['team_b'] }}</span>
                                @if($tossPredictedTeam === $selectedMatch['team_b'])
                                    <span class="px-2 py-0.5 rounded-full bg-amber-400 text-slate-950 text-[10px] font-black uppercase">Selected</span>
                                @endif
                            </button>
                        </div>
                    </div>

                    <!-- Step 3: Select CricGems Entry -->
                    <div class="space-y-2.5">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-black uppercase tracking-wider text-slate-300">
                                Step 3 — Entry CricGems
                            </span>
                            <span class="text-xs font-bold text-emerald-300">
                                Win 2x ({{ number_format((int) $selectedGems * 2) }} 💎)
                            </span>
                        </div>
                        <div class="grid grid-cols-5 gap-2">
                            @foreach($tossEntryTiers as $tier)
                                <button
                                    type="button"
                                    wire:click="$set('selectedGems', {{ $tier }})"
                                    class="py-2.5 px-2 rounded-xl border text-xs font-mono font-black transition text-center {{ (int) $selectedGems === (int) $tier ? 'bg-amber-400 text-slate-950 border-amber-400 shadow-md shadow-amber-500/20' : 'bg-slate-950 border-slate-800 text-slate-200 hover:border-slate-600' }}"
                                >
                                    {{ $tier }} 💎
                                </button>
                            @endforeach
                        </div>
                    </div>

                    <!-- Submit CTA -->
                    <div class="pt-2">
                        <button
                            type="button"
                            wire:click="lockTossPrediction"
                            wire:loading.attr="disabled"
                            class="w-full py-3.5 px-5 rounded-xl bg-amber-400 hover:bg-amber-300 disabled:opacity-60 text-slate-950 text-sm font-black uppercase tracking-wider shadow-lg shadow-amber-500/20 transition"
                        >
                            <span wire:loading.remove wire:target="lockTossPrediction">🪙 Lock Toss Prediction</span>
                            <span wire:loading wire:target="lockTossPrediction">Locking Prediction...</span>
                        </button>
                    </div>
                @endif
            </section>

            <!-- My Toss Predictions History -->
            @if($user)
                <section class="rounded-2xl bg-slate-900/90 border border-slate-800 p-4 sm:p-6 shadow-xl space-y-4">
                    <h2 class="text-base sm:text-lg font-black text-white">
                        My Toss Predictions
                    </h2>

                    @if($myTossPredictions->isEmpty())
                        <p class="text-xs text-slate-400">
                            You haven't made any toss predictions yet. Pick a match above to get started!
                        </p>
                    @else
                        <div class="space-y-2.5">
                            @foreach($myTossPredictions as $pred)
                                @php
                                    $statusBadge = match($pred->status) {
                                        'won' => ['label' => 'Won +2x', 'class' => 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30'],
                                        'lost' => ['label' => 'Lost', 'class' => 'bg-rose-500/15 text-rose-300 border-rose-500/30'],
                                        'refunded' => ['label' => 'Refunded', 'class' => 'bg-slate-700/40 text-slate-300 border-slate-600'],
                                        default => ['label' => 'Pending Toss', 'class' => 'bg-amber-500/15 text-amber-300 border-amber-500/30'],
                                    };
                                @endphp
                                <div class="p-3.5 rounded-xl bg-slate-950 border border-slate-800 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                    <div class="space-y-0.5">
                                        <div class="text-xs sm:text-sm font-bold text-white">
                                            {{ $pred->team_a }} vs {{ $pred->team_b }}
                                        </div>
                                        <div class="text-[11px] text-slate-400">
                                            Picked <strong class="text-amber-300">{{ $pred->predicted_team }}</strong> • Entry: {{ number_format((int) $pred->entry_gems) }} 💎 • {{ $pred->status === 'won' ? 'Won' : 'Potential' }}: {{ number_format($pred->status === 'won' ? (int) $pred->payout_gems : ((int) $pred->entry_gems * 2)) }} 💎
                                        </div>
                                    </div>
                                    <span class="px-2.5 py-1 rounded-full border text-[11px] font-bold self-start sm:self-center {{ $statusBadge['class'] }}">
                                        {{ $statusBadge['label'] }}
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </section>
            @endif
        </main>
    </div>

    <x-footer />
    <x-bottom-nav />
</div>
