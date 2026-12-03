<div class="min-h-screen bg-slate-950 text-slate-100 pb-24 md:pb-8 flex flex-col justify-between">
    <div>
        <x-header />

        <main class="max-w-7xl mx-auto w-full px-3 sm:px-6 lg:px-8 py-5 sm:py-8 space-y-6">
            <!-- Hero Header & Captain Identity -->
            <section class="relative rounded-2xl bg-gradient-to-br from-slate-900 via-[#0F172A] to-amber-950/25 border border-white/10 p-4 sm:p-6 shadow-2xl overflow-hidden">
                <div class="absolute -top-16 -right-16 w-48 h-48 bg-amber-500/10 rounded-full blur-3xl pointer-events-none"></div>
                <div class="relative flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                    <div>
                        <div class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-amber-500/15 border border-amber-500/30 text-amber-300 text-[10px] font-black uppercase tracking-wider mb-2">
                            <span>🎮</span> Free Virtual Games
                        </div>
                        <h1 class="text-2xl sm:text-3xl font-black text-white tracking-tight">
                            Cricket Games Hub
                        </h1>
                        <p class="text-xs sm:text-sm text-slate-300 mt-1 max-w-2xl">
                            Play free cricket games with virtual <strong class="text-amber-300">CricGems</strong> — no real money involved.
                        </p>
                    </div>

                    @if($user)
                        <div class="bg-slate-950/80 border border-slate-800 rounded-2xl p-3.5 sm:p-4 min-w-[260px] space-y-2.5">
                            <div class="flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="text-[10px] uppercase font-bold tracking-wider text-slate-400">Your Captain Tag</div>
                                    <div class="text-sm font-black text-amber-300 truncate">
                                        {{ $user->captainTitle() }}
                                    </div>
                                </div>
                                <span class="px-2.5 py-1 rounded-xl text-xs font-mono font-black shrink-0 {{ (int) $user->cric_gems >= 100 ? 'bg-emerald-500/15 text-emerald-300 border border-emerald-500/30' : 'bg-amber-500/15 text-amber-300 border border-amber-500/30' }}">
                                    💎 {{ number_format((int) ($user->cric_gems ?? 0)) }} CricGems
                                </span>
                            </div>

                            @if(!$editingUsername)
                                <button
                                    type="button"
                                    wire:click="toggleUsernameEditor"
                                    class="w-full py-1.5 px-3 rounded-xl bg-slate-800 hover:bg-slate-700 border border-slate-700 text-[11px] font-bold text-slate-200 transition flex items-center justify-center gap-1.5"
                                >
                                    <span>✏️</span>
                                    <span>{{ $user->captain_username ? 'Update Captain Username' : 'Set Custom Captain Username' }}</span>
                                </button>
                            @else
                                <form wire:submit="saveCaptainUsername" class="space-y-2">
                                    <input
                                        type="text"
                                        wire:model="captainUsernameInput"
                                        placeholder="e.g. KingKohli_99"
                                        maxlength="24"
                                        class="w-full bg-slate-900 border border-amber-500/40 rounded-xl px-3 py-1.5 text-xs text-white placeholder-slate-500 focus:outline-none focus:ring-1 focus:ring-amber-400"
                                    >
                                    <div class="flex items-center gap-2">
                                        <button type="submit" class="flex-1 py-1.5 rounded-xl bg-amber-400 hover:bg-amber-300 text-slate-950 text-xs font-black transition">
                                            Save
                                        </button>
                                        <button type="button" wire:click="toggleUsernameEditor" class="px-3 py-1.5 rounded-xl bg-slate-800 text-slate-300 text-xs font-bold">
                                            Cancel
                                        </button>
                                    </div>
                                </form>
                            @endif

                            @if($usernameMessage)
                                <div class="text-[11px] text-emerald-300 font-semibold">{{ $usernameMessage }}</div>
                            @endif
                            @if($usernameError)
                                <div class="text-[11px] text-rose-300 font-semibold">{{ $usernameError }}</div>
                            @endif
                        </div>
                    @else
                        <a
                            href="{{ route('google.redirect', ['intended' => '/games']) }}"
                            class="inline-flex items-center justify-center gap-2 px-5 py-3 rounded-xl bg-amber-400 hover:bg-amber-300 text-slate-950 text-xs font-black uppercase tracking-wider shadow-lg shadow-amber-500/20 transition shrink-0"
                        >
                            <span>Sign In with Google &amp; Get +500 💎</span>
                            <span>→</span>
                        </a>
                    @endif
                </div>
            </section>

            <!-- Flagship Game Cards -->
            <section class="grid grid-cols-1 md:grid-cols-2 gap-5">
                <!-- Card 1: Toss Prediction -->
                <div class="group relative rounded-2xl bg-gradient-to-br from-slate-900 via-slate-900 to-amber-950/20 border border-slate-800 hover:border-amber-500/50 p-5 sm:p-6 shadow-xl transition-all flex flex-col justify-between gap-4">
                    <div class="space-y-2.5">
                        <div class="flex items-center justify-between gap-2 flex-wrap">
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-amber-500/15 border border-amber-500/30 text-amber-300 text-[10px] font-black uppercase tracking-wider">
                                Solo • 2x Reward
                            </span>
                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-emerald-500/15 border border-emerald-500/30 text-emerald-300 text-[11px] font-bold">
                                {{ $openTossMatchesCount }} Open {{ \Illuminate\Support\Str::plural('Match', $openTossMatchesCount) }}
                            </span>
                        </div>

                        <h2 class="text-xl sm:text-2xl font-black text-white tracking-tight">
                            🪙 Toss Prediction
                        </h2>

                        <p class="text-xs sm:text-sm text-slate-300 leading-relaxed">
                            Pick who wins the toss on upcoming matches before the 5-minute lock and win 2x CricGems.
                        </p>
                    </div>

                    <div class="pt-1">
                        <a
                            href="{{ route('games.toss') }}"
                            wire:navigate
                            class="w-full inline-flex items-center justify-center gap-2 px-5 py-3 rounded-xl bg-amber-400 hover:bg-amber-300 text-slate-950 text-xs sm:text-sm font-black uppercase tracking-wider shadow-lg shadow-amber-500/20 transition"
                        >
                            <span>Play Toss Prediction →</span>
                        </a>
                    </div>
                </div>

                <!-- Card 2: Captain Squad Battle -->
                <div class="group relative rounded-2xl bg-gradient-to-br from-slate-900 via-slate-900 to-emerald-950/20 border border-slate-800 hover:border-emerald-500/50 p-5 sm:p-6 shadow-xl transition-all flex flex-col justify-between gap-4">
                    <div class="space-y-2.5">
                        <div class="flex items-center justify-between gap-2 flex-wrap">
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-emerald-500/15 border border-emerald-500/30 text-emerald-300 text-[10px] font-black uppercase tracking-wider">
                                1v1 Friends • Live Draft
                            </span>
                            @if($pendingChallengesCount > 0)
                                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-rose-500/20 border border-rose-500/40 text-rose-200 text-[11px] font-bold">
                                    🔔 {{ $pendingChallengesCount }} Pending {{ \Illuminate\Support\Str::plural('Challenge', $pendingChallengesCount) }}
                                </span>
                            @elseif($activeBattlesCount > 0)
                                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-sky-500/15 border border-sky-500/30 text-sky-300 text-[11px] font-bold">
                                    ⚡ {{ $activeBattlesCount }} Active {{ \Illuminate\Support\Str::plural('Battle', $activeBattlesCount) }}
                                </span>
                            @endif
                        </div>

                        <h2 class="text-xl sm:text-2xl font-black text-white tracking-tight">
                            ⚔️ Captain Squad Battle
                        </h2>

                        <p class="text-xs sm:text-sm text-slate-300 leading-relaxed">
                            Challenge a friend, draft 5v5 or 3v3 players turn-by-turn, and earn 1 CricGem per run scored.
                        </p>
                    </div>

                    <div class="pt-1">
                        <a
                            href="{{ route('games.captain-battle') }}"
                            wire:navigate
                            class="w-full inline-flex items-center justify-center gap-2 px-5 py-3 rounded-xl bg-emerald-400 hover:bg-emerald-300 text-slate-950 text-xs sm:text-sm font-black uppercase tracking-wider shadow-lg shadow-emerald-500/20 transition"
                        >
                            <span>Start 1v1 Battle →</span>
                        </a>
                    </div>
                </div>
            </section>

            <!-- How CricGems Work (Clean Mobile Guide + SEO Context) -->
            <section class="rounded-2xl bg-slate-900/70 border border-slate-800 p-4 sm:p-5 space-y-3">
                <h2 class="text-sm font-black text-white uppercase tracking-wider">
                    How Free Cricket Games &amp; CricGems Work
                </h2>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs text-slate-300">
                    <div class="p-3 rounded-xl bg-slate-950/80 border border-slate-800/80 space-y-1">
                        <div class="font-bold text-amber-300">1. Earn Free CricGems</div>
                        <p class="text-slate-400 leading-relaxed">Get +500 CricGems on sign-in plus daily streak rewards and guest article bonuses.</p>
                    </div>
                    <div class="p-3 rounded-xl bg-slate-950/80 border border-slate-800/80 space-y-1">
                        <div class="font-bold text-emerald-300">2. Predict Toss or Draft XI</div>
                        <p class="text-slate-400 leading-relaxed">Enter Solo Toss Predictions before the 5-minute cutoff or draft 3v3 / 5v5 T20 &amp; ODI squads with friends.</p>
                    </div>
                    <div class="p-3 rounded-xl bg-slate-950/80 border border-slate-800/80 space-y-1">
                        <div class="font-bold text-cyan-300">3. Instant Auto-Settlement</div>
                        <p class="text-slate-400 leading-relaxed">Winnings settle automatically after the toss or match ends. Virtual loyalty points only — zero real-money betting.</p>
                    </div>
                </div>
            </section>
        </main>
    </div>

    <x-footer />
    <x-bottom-nav />
</div>
