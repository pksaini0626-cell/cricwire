<div class="min-h-screen bg-[#070B12] text-[#F8FAFC] flex flex-col">
    <x-header />

    <main class="flex-1 max-w-[1100px] w-full mx-auto px-4 sm:px-6 py-6 sm:py-8 pb-24 sm:pb-12 space-y-6">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-800/80 pb-4">
            <div>
                <span class="inline-flex items-center gap-1.5 text-[10px] font-black uppercase tracking-widest text-amber-400 bg-amber-500/10 border border-amber-500/25 px-2.5 py-0.5 rounded-full">
                    🗳️ Community Sentiment
                </span>
                <h1 class="text-xl sm:text-2xl font-extrabold text-white mt-2">Cricket Fan Polls</h1>
                <p class="text-xs sm:text-sm text-slate-400 mt-1">Vote on upcoming &amp; live cricket clashes and see what fans think.</p>
            </div>
            <a href="{{ route('home') }}" wire:navigate class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 border border-slate-700/70 text-xs font-bold text-slate-200 transition self-start sm:self-auto">
                ← Back to Live Scores
            </a>
        </div>

        @if($polls->isEmpty())
            <div class="rounded-2xl bg-slate-900/70 border border-slate-800 p-8 sm:p-12 text-center space-y-3">
                <div class="text-4xl">🗳️</div>
                <h2 class="text-base sm:text-lg font-bold text-white">No active polls right now</h2>
                <p class="text-xs sm:text-sm text-slate-400 max-w-md mx-auto">
                    New fan prediction polls are published automatically as matches go live. Check back soon or explore live matches!
                </p>
                <div class="pt-2">
                    <a href="{{ route('home') }}" wire:navigate class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-400 text-slate-950 text-xs font-black transition">
                        Explore Live Matches →
                    </a>
                </div>
            </div>
        @else
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @foreach($polls as $poll)
                    @php
                        $votesA = (int) ($poll->votes_a ?? 0);
                        $votesB = (int) ($poll->votes_b ?? 0);
                        $votesC = !empty($poll->option_c) ? (int) ($poll->votes_c ?? 0) : 0;
                        $total = $votesA + $votesB + $votesC;
                        $pctA = $total > 0 ? (int) round(($votesA / $total) * 100) : 0;
                        $pctB = $total > 0 ? (int) round(($votesB / $total) * 100) : 0;
                        $pctC = !empty($poll->option_c) && $total > 0 ? max(0, 100 - $pctA - $pctB) : 0;
                        $userChoice = $votedPolls[$poll->id] ?? null;
                    @endphp
                    <div class="rounded-2xl bg-[#111B2B] border border-[#253248] p-4 sm:p-5 flex flex-col justify-between space-y-4 shadow-lg">
                        <div class="space-y-1.5">
                            <div class="flex items-center justify-between gap-2 text-[10px] font-bold uppercase tracking-wider text-amber-400">
                                <span>Fan Pulse</span>
                                <span class="text-slate-400 font-mono">{{ number_format($total) }} {{ $total === 1 ? 'vote' : 'votes' }}</span>
                            </div>
                            <h2 class="text-sm sm:text-base font-bold text-white leading-snug">{{ $poll->question }}</h2>
                        </div>

                        <div class="space-y-2">
                            @foreach(['option_a' => [$poll->option_a, $pctA, 'amber'], 'option_b' => [$poll->option_b, $pctB, 'cyan'], 'option_c' => [$poll->option_c, $pctC, 'emerald']] as $optKey => $optMeta)
                                @if(!empty($optMeta[0]))
                                    @php
                                        $isSelected = $userChoice === $optKey;
                                        $barColor = match($optMeta[2]) {
                                            'cyan' => 'bg-cyan-500/20',
                                            'emerald' => 'bg-emerald-500/20',
                                            default => 'bg-amber-500/20',
                                        };
                                        $pctColor = match($optMeta[2]) {
                                            'cyan' => 'text-cyan-400',
                                            'emerald' => 'text-emerald-400',
                                            default => 'text-amber-400',
                                        };
                                    @endphp
                                    <button
                                        type="button"
                                        wire:click="vote({{ $poll->id }}, '{{ $optKey }}')"
                                        @if($userChoice !== null) disabled @endif
                                        class="relative w-full text-left px-3.5 py-2.5 rounded-xl border transition overflow-hidden flex items-center justify-between gap-2 {{ $isSelected ? 'border-amber-400 bg-slate-900' : 'border-[#253248] bg-[#0D1422] hover:bg-[#172337]' }} disabled:cursor-default"
                                    >
                                        @if($total > 0)
                                            <span class="absolute inset-y-0 left-0 {{ $barColor }} transition-all duration-300" style="width: {{ $optMeta[1] }}%;"></span>
                                        @endif
                                        <span class="relative text-xs sm:text-sm font-semibold text-slate-100 truncate">
                                            {{ $optMeta[0] }}
                                            @if($isSelected)
                                                <span class="ml-1 text-[10px] text-amber-400 font-bold">✓ Your vote</span>
                                            @endif
                                        </span>
                                        <span class="relative text-xs font-mono font-bold {{ $pctColor }} shrink-0">{{ $optMeta[1] }}%</span>
                                    </button>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </main>

    <x-footer />
    <x-bottom-nav />
</div>
