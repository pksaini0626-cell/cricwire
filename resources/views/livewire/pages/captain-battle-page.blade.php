<div class="min-h-screen bg-slate-950 text-slate-100 pb-24 md:pb-8 flex flex-col justify-between">
    <div>
        <x-header />

        <main class="max-w-7xl mx-auto w-full px-3 sm:px-6 lg:px-8 py-5 sm:py-8 space-y-6">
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
                        href="{{ route('google.redirect', ['intended' => '/games/captain-battle']) }}"
                        class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-amber-400 hover:bg-amber-300 text-slate-950 text-xs font-black uppercase tracking-wider transition"
                    >
                        <span>Sign In &amp; Get +500 💎</span>
                        <span>→</span>
                    </a>
                @endif
            </div>

            <!-- Header Card -->
            <section class="rounded-2xl bg-gradient-to-br from-slate-900 via-[#0F172A] to-emerald-950/20 border border-white/10 p-4 sm:p-6 shadow-xl">
                <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-emerald-500/15 border border-emerald-500/30 text-emerald-300 text-[10px] font-black uppercase tracking-wider mb-2">
                    ⚔️ 1v1 Friends • Live Squad Draft
                </div>
                <h1 class="text-2xl sm:text-3xl font-black text-white tracking-tight">
                    Captain Squad Battle
                </h1>
                <p class="text-xs sm:text-sm text-slate-300 mt-1 max-w-2xl">
                    Challenge a friend on any upcoming <strong class="text-amber-300">T20 or ODI</strong> match. Draft <strong class="text-emerald-300">5v5</strong> or <strong class="text-emerald-300">3v3</strong> players live and win <strong class="text-amber-300">1 CricGem per run</strong>.
                </p>

                @if($user && (int) $user->cric_gems < 100)
                    <div class="mt-4 p-3 rounded-xl bg-rose-500/10 border border-rose-500/30 text-xs text-rose-200">
                        ⚠️ Minimum <strong>100 CricGems</strong> required to start or accept a battle. Earn gems via daily streaks on <a href="{{ route('more') }}" wire:navigate class="underline text-amber-300 font-bold">Profile &amp; Rewards</a>.
                    </div>
                @endif

                <!-- Simple How It Works -->
                <div class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                    <div class="p-3 rounded-xl bg-slate-950/70 border border-white/5">
                        <div class="text-xs font-black text-emerald-300">1. Challenge a Friend</div>
                        <p class="text-[11px] text-slate-400 mt-0.5">Pick a friend, an upcoming T20/ODI match, and 5v5 or 3v3 mode.</p>
                    </div>
                    <div class="p-3 rounded-xl bg-slate-950/70 border border-white/5">
                        <div class="text-xs font-black text-amber-300">2. Draft Players Live</div>
                        <p class="text-[11px] text-slate-400 mt-0.5">Take turns picking real players before the match locks (5 mins before start).</p>
                    </div>
                    <div class="p-3 rounded-xl bg-slate-950/70 border border-white/5">
                        <div class="text-xs font-black text-sky-300">3. Win CricGems</div>
                        <p class="text-[11px] text-slate-400 mt-0.5">Your squad scores from real match runs. Higher total wins 1 💎 per run!</p>
                    </div>
                </div>
            </section>

            <!-- Incoming Challenges -->
            @if($user && $incomingChallenges->isNotEmpty())
                <section class="rounded-2xl bg-slate-900/90 border border-amber-500/30 p-4 sm:p-6 shadow-xl space-y-3">
                    <h2 class="text-base sm:text-lg font-black text-amber-300">
                        🔔 Incoming Challenges ({{ $incomingChallenges->count() }})
                    </h2>
                    <div class="space-y-2.5">
                        @foreach($incomingChallenges as $challenge)
                            <div class="p-3.5 rounded-xl bg-slate-950 border border-slate-800 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div class="space-y-0.5">
                                    <div class="text-sm font-bold text-white">
                                        {{ $challenge->challenger?->captainTitle() ?? 'Captain' }} challenged you!
                                    </div>
                                    <div class="text-xs text-slate-400">
                                        {{ $challenge->team_a }} vs {{ $challenge->team_b }} • {{ $challenge->team_size }}v{{ $challenge->team_size }}
                                    </div>
                                </div>
                                <div class="flex items-center gap-2">
                                    <button
                                        type="button"
                                        wire:click="acceptChallenge({{ $challenge->id }})"
                                        class="px-4 py-2 rounded-xl bg-emerald-400 hover:bg-emerald-300 text-slate-950 text-xs font-black transition"
                                    >
                                        Accept &amp; Draft
                                    </button>
                                    <button
                                        type="button"
                                        wire:click="declineChallenge({{ $challenge->id }})"
                                        class="px-3 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-300 text-xs font-bold transition"
                                    >
                                        Decline
                                    </button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif

            <!-- Create 1v1 Challenge -->
            <section class="rounded-2xl bg-slate-900/90 border border-slate-800 p-4 sm:p-6 shadow-xl space-y-5">
                <h2 class="text-base sm:text-lg font-black text-white">
                    Create 1v1 Challenge
                </h2>

                @if($challengeError)
                    <div class="p-3 rounded-xl bg-rose-500/15 border border-rose-500/30 text-xs text-rose-200 font-semibold">
                        {{ $challengeError }}
                    </div>
                @endif
                @if($challengeSuccess)
                    <div class="p-3 rounded-xl bg-emerald-500/15 border border-emerald-500/30 text-xs text-emerald-200 font-semibold">
                        {{ $challengeSuccess }}
                    </div>
                @endif

                @if(!$user)
                    <div class="p-4 rounded-xl bg-slate-950 border border-slate-800 text-xs text-slate-300 flex items-center justify-between gap-3">
                        <span>Sign in with Google to challenge friends and draft your squad.</span>
                        <a href="{{ route('google.redirect', ['intended' => '/games/captain-battle']) }}" class="px-4 py-2 rounded-xl bg-amber-400 text-slate-950 font-black">
                            Sign In →
                        </a>
                    </div>
                @else
                    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
                        <!-- Step 1: Select Friend -->
                        <div class="space-y-2.5">
                            <div class="text-xs font-black uppercase tracking-wider text-slate-300">
                                1. Select Friend
                            </div>
                            @if($friends->isEmpty())
                                <div class="p-3.5 rounded-xl bg-slate-950 border border-slate-800 text-xs text-slate-400">
                                    No friends added yet. Add friends in <a href="{{ route('more') }}" wire:navigate class="text-amber-300 underline font-bold">More → Friends</a> to send a challenge.
                                </div>
                            @else
                                <div class="space-y-1.5 max-h-52 overflow-y-auto pr-1">
                                    @foreach($friends as $friend)
                                        <button
                                            type="button"
                                            wire:click="selectOpponent({{ $friend->id }})"
                                            class="w-full p-2.5 rounded-xl border text-left transition flex items-center justify-between gap-2 {{ (int) $selectedOpponentId === (int) $friend->id ? 'bg-emerald-500/15 border-emerald-400 text-white' : 'bg-slate-950 border-slate-800 hover:border-slate-700 text-slate-300' }}"
                                        >
                                            <span class="text-xs font-bold truncate">{{ $friend->captainTitle() }}</span>
                                            <span class="text-[11px] font-black {{ (int) $selectedOpponentId === (int) $friend->id ? 'text-emerald-300' : 'text-slate-500' }}">
                                                {{ (int) $selectedOpponentId === (int) $friend->id ? 'Selected ✓' : 'Select' }}
                                            </span>
                                        </button>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <!-- Step 2: Select Match -->
                        <div class="space-y-2.5">
                            <div class="flex items-center justify-between gap-2">
                                <div class="text-xs font-black uppercase tracking-wider text-slate-300">
                                    2. Select Match
                                </div>
                                <div class="inline-flex items-center gap-1 bg-slate-950 border border-slate-800 rounded-lg p-0.5">
                                    <button
                                        type="button"
                                        wire:click="setMatchFilter('today')"
                                        class="px-2 py-0.5 rounded-md text-[10px] font-bold {{ $matchFilter === 'today' ? 'bg-emerald-400 text-slate-950' : 'text-slate-400' }}"
                                    >
                                        Today
                                    </button>
                                    <button
                                        type="button"
                                        wire:click="setMatchFilter('top10')"
                                        class="px-2 py-0.5 rounded-md text-[10px] font-bold {{ $matchFilter === 'top10' ? 'bg-emerald-400 text-slate-950' : 'text-slate-400' }}"
                                    >
                                        Top 10
                                    </button>
                                </div>
                            </div>

                            <select
                                wire:model.live="selectedMatchId"
                                class="w-full bg-slate-950 border border-slate-700 focus:border-emerald-400 rounded-xl px-3 py-2.5 text-xs text-white font-semibold focus:outline-none"
                            >
                                <option value="">-- Choose an upcoming match --</option>
                                @foreach($eligibleMatches as $em)
                                    <option value="{{ $em['match_id'] }}">
                                        {{ $em['team_a'] }} vs {{ $em['team_b'] }} ({{ $em['format'] }}) — {{ $em['ist_time_label'] ?? '' }}
                                    </option>
                                @endforeach
                            </select>
                            @if(empty($eligibleMatches))
                                <p class="text-[11px] text-amber-300">
                                    No upcoming matches found for "{{ $matchFilter === 'today' ? 'Today' : 'Top 10' }}".
                                    @if($matchFilter === 'today')
                                        Try switching to <button type="button" wire:click="setMatchFilter('top10')" class="underline font-bold">Top 10</button>.
                                    @endif
                                </p>
                            @endif
                        </div>

                        <!-- Step 3: Squad Mode & Send -->
                        <div class="space-y-3">
                            <div class="text-xs font-black uppercase tracking-wider text-slate-300">
                                3. Squad Mode
                            </div>
                            <div class="grid grid-cols-2 gap-2">
                                <button
                                    type="button"
                                    wire:click="selectTeamSize(5)"
                                    class="py-2.5 px-3 rounded-xl border text-xs font-black transition {{ $selectedTeamSize === 5 ? 'bg-emerald-400 text-slate-950 border-emerald-400' : 'bg-slate-950 border-slate-800 text-slate-300 hover:border-slate-700' }}"
                                >
                                    5v5 Squad
                                </button>
                                <button
                                    type="button"
                                    wire:click="selectTeamSize(3)"
                                    class="py-2.5 px-3 rounded-xl border text-xs font-black transition {{ $selectedTeamSize === 3 ? 'bg-emerald-400 text-slate-950 border-emerald-400' : 'bg-slate-950 border-slate-800 text-slate-300 hover:border-slate-700' }}"
                                >
                                    3v3 Quick
                                </button>
                            </div>

                            <button
                                type="button"
                                wire:click="sendChallenge"
                                wire:loading.attr="disabled"
                                class="w-full py-3 px-4 rounded-xl bg-emerald-400 hover:bg-emerald-300 disabled:opacity-60 text-slate-950 text-xs font-black uppercase tracking-wider transition"
                            >
                                <span wire:loading.remove wire:target="sendChallenge">⚔️ Send 1v1 Challenge</span>
                                <span wire:loading wire:target="sendChallenge">Sending...</span>
                            </button>
                        </div>
                    </div>
                @endif
            </section>

            <!-- My Active & Past Battles -->
            @if($user)
                <section class="grid grid-cols-1 lg:grid-cols-2 gap-5">
                    <div class="rounded-2xl bg-slate-900/90 border border-slate-800 p-4 sm:p-5 space-y-3">
                        <h3 class="text-sm sm:text-base font-black text-white">My Active Battles</h3>
                        @if($myActiveBattles->isEmpty())
                            <p class="text-xs text-slate-400">No active battles right now.</p>
                        @else
                            <div class="space-y-2">
                                @foreach($myActiveBattles as $b)
                                    <a
                                        href="{{ route('games.battle.show', $b->slug) }}"
                                        wire:navigate
                                        class="block p-3 rounded-xl bg-slate-950 border border-slate-800 hover:border-emerald-500/40 transition"
                                    >
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="text-xs font-bold text-white">
                                                {{ $b->challenger?->captainTitle() }} vs {{ $b->opponent?->captainTitle() }}
                                            </span>
                                            <span class="px-2 py-0.5 rounded-full bg-emerald-500/15 text-emerald-300 text-[10px] font-bold uppercase">
                                                {{ str_replace('_', ' ', $b->status) }}
                                            </span>
                                        </div>
                                        <div class="text-[11px] text-slate-400 mt-1">
                                            {{ $b->team_a }} vs {{ $b->team_b }} • {{ $b->team_size }}v{{ $b->team_size }}
                                        </div>
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    <div class="rounded-2xl bg-slate-900/90 border border-slate-800 p-4 sm:p-5 space-y-3">
                        <h3 class="text-sm sm:text-base font-black text-white">Public &amp; Recent Battles</h3>
                        @if($publicBattles->isEmpty())
                            <p class="text-xs text-slate-400">No public battles yet.</p>
                        @else
                            <div class="space-y-2">
                                @foreach($publicBattles as $pb)
                                    <a
                                        href="{{ route('games.battle.show', $pb->slug) }}"
                                        wire:navigate
                                        class="block p-3 rounded-xl bg-slate-950 border border-slate-800 hover:border-slate-700 transition"
                                    >
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="text-xs font-bold text-white">
                                                {{ $pb->challenger?->captainTitle() }} vs {{ $pb->opponent?->captainTitle() }}
                                            </span>
                                            <span class="px-2 py-0.5 rounded-full bg-slate-800 text-slate-300 text-[10px] font-bold uppercase">
                                                {{ str_replace('_', ' ', $pb->status) }}
                                            </span>
                                        </div>
                                        <div class="text-[11px] text-slate-400 mt-1">
                                            {{ $pb->team_a }} vs {{ $pb->team_b }} • {{ $pb->team_size }}v{{ $pb->team_size }}
                                        </div>
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </section>
            @endif
        </main>
    </div>

    <x-footer />
    <x-bottom-nav />
</div>
