<header class="sticky top-0 z-40 bg-slate-900/90 backdrop-blur-xl border-b border-white/10 shadow-lg">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-3 flex items-center justify-between">
        <!-- Brand / Logo (Mobile & Desktop) -->
        <div class="flex items-center space-x-3 shrink-0">
            <a href="{{ url('/') }}" wire:navigate class="flex items-center space-x-2.5 group">
                <x-cricwire-logo size="normal" />
            </a>
        </div>

        <!-- Center Desktop Nav Links (Hidden on Mobile, Visible on md & lg) -->
        @php
            $currentRoute = request()->route()?->getName();
            $currentPath = request()->path();

            $navItems = [
                ['label' => 'Live Scores', 'url' => url('/'), 'active' => request()->is('/') || $currentRoute === 'home'],
                ['label' => 'Schedule', 'url' => route('schedule'), 'active' => str_starts_with($currentPath, 'cricket-schedule') || $currentRoute === 'schedule'],
                ['label' => 'Series', 'url' => route('series.index'), 'active' => str_starts_with($currentPath, 'cricket-series') || $currentRoute === 'series.index' || $currentRoute === 'series.detail'],
                ['label' => '🎮 Games', 'url' => route('games.index'), 'active' => str_starts_with($currentPath, 'games') || $currentRoute === 'games.index' || $currentRoute === 'games.battle.show'],
                ['label' => 'News', 'url' => route('news.index'), 'active' => str_starts_with($currentPath, 'cricket-news') || $currentRoute === 'news.index'],
                ['label' => 'Polls', 'url' => route('polls'), 'active' => str_starts_with($currentPath, 'polls') || $currentRoute === 'polls'],
                ['label' => 'Rankings', 'url' => route('rankings'), 'active' => str_starts_with($currentPath, 'cricket-rankings') || $currentRoute === 'rankings'],
            ];
        @endphp

        <nav class="hidden md:flex items-center space-x-1 lg:space-x-2">
            @foreach($navItems as $item)
                <a 
                    href="{{ $item['url'] }}" 
                    wire:navigate 
                    class="px-3 py-1.5 rounded-xl text-xs lg:text-sm font-semibold transition-all relative group {{ $item['active'] ? 'text-amber-400 bg-amber-500/10 font-bold' : 'text-slate-300 hover:text-white hover:bg-slate-800/60' }}"
                >
                    {{ $item['label'] }}
                    @if($item['active'])
                        <span class="absolute bottom-0 left-3 right-3 h-0.5 bg-gradient-to-r from-amber-400 to-yellow-300 rounded-full shadow-[0_0_8px_rgba(245,158,11,0.8)]"></span>
                    @endif
                </a>
            @endforeach
        </nav>

        <!-- Right Side: Dark Mode, Search Bar, Live Alert & Google Auth -->
        <div class="flex items-center space-x-2.5 sm:space-x-3 shrink-0">
            <!-- Search Bar (Desktop) -->
            <div class="hidden lg:flex items-center relative">
                <input 
                    type="text" 
                    placeholder="Search teams, series, matches..." 
                    class="w-48 xl:w-60 bg-slate-800/80 border border-slate-700/70 focus:border-amber-400/80 rounded-xl px-3 py-1.5 pl-8 text-xs text-slate-100 placeholder-slate-400 focus:outline-none focus:ring-1 focus:ring-amber-400/50 transition-all"
                >
                <svg class="w-3.5 h-3.5 text-slate-400 absolute left-2.5 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35m1.35-5.65a7 7 0 11-14 0 7 7 0 0114 0z"/>
                </svg>
            </div>

            <!-- Dark Mode Indicator Pill -->
            <div class="hidden sm:flex items-center justify-center p-1.5 rounded-xl bg-slate-800/70 border border-slate-700/50 text-amber-400 text-xs" title="Dark Theme Active">
                <span>🌙</span>
            </div>

            <!-- In-App Notification Bell & Dropdown Drawer -->
            <div 
                x-data="{
                    open: false,
                    loading: false,
                    notifications: [],
                    hasUnread: false,
                    lastSeenId: parseInt(localStorage.getItem('cricwire_last_seen_notif_id') || '0'),
                    init() {
                        this.fetchLatest();
                    },
                    async fetchLatest() {
                        try {
                            const res = await fetch('/api/notifications/latest');
                            const json = await res.json();
                            if (json.success && json.data) {
                                this.notifications = json.data;
                                const latestBroadcast = this.notifications.find(n => n.source !== 'user');
                                const hasNewBroadcast = latestBroadcast ? (latestBroadcast.id > this.lastSeenId) : false;
                                const hasUserUnread = (json.unread_user_count || 0) > 0 || this.notifications.some(n => n.is_unread);
                                this.hasUnread = hasUserUnread || hasNewBroadcast;
                            }
                        } catch (e) {
                            console.error('Error fetching notifications:', e);
                        }
                    },
                    toggle() {
                        this.open = !this.open;
                        if (this.open) {
                            this.markAsSeen();
                            this.fetchLatest();
                        }
                    },
                    async markAsSeen() {
                        const latestBroadcast = this.notifications.find(n => n.source !== 'user');
                        if (latestBroadcast) {
                            localStorage.setItem('cricwire_last_seen_notif_id', latestBroadcast.id.toString());
                            this.lastSeenId = latestBroadcast.id;
                        }
                        this.hasUnread = false;
                        this.notifications = this.notifications.map(n => ({ ...n, is_unread: false }));
                        try {
                            const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
                            await fetch('/api/notifications/mark-read', {
                                method: 'POST',
                                headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }
                            });
                        } catch (e) {}
                    },
                    getIcon(type) {
                        switch(type) {
                            case 'battle_challenge': return '⚔️';
                            case 'battle_accepted': return '🪙';
                            case 'battle_playing_xi': return '🏏';
                            case 'battle_result': return '🏆';
                            case 'toss_prediction_result': return '🪙';
                            case 'match': return '🏏';
                            case 'poll': return '📊';
                            case 'news': return '🚨';
                            default: return '📢';
                        }
                    },
                    timeAgo(dateString) {
                        if (!dateString) return '';
                        const date = new Date(dateString);
                        const now = new Date();
                        const seconds = Math.floor((now - date) / 1000);
                        if (seconds < 60) return 'Just now';
                        const minutes = Math.floor(seconds / 60);
                        if (minutes < 60) return minutes + 'm ago';
                        const hours = Math.floor(minutes / 60);
                        if (hours < 24) return hours + 'h ago';
                        const days = Math.floor(hours / 24);
                        return days + 'd ago';
                    }
                }"
                class="relative"
                @click.outside="open = false"
            >
                <button 
                    @click="toggle()" 
                    type="button"
                    class="relative p-2 rounded-xl bg-slate-800/80 hover:bg-slate-700/80 border border-white/10 hover:border-amber-400/50 text-slate-300 hover:text-white transition shadow-sm focus:outline-none"
                    aria-label="Notification Center"
                >
                    <svg class="w-4 h-4 text-slate-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                    </svg>

                    <!-- Pulsing Unread Badge Dot -->
                    <template x-if="hasUnread">
                        <span class="absolute top-1.5 right-1.5 flex h-2.5 w-2.5">
                            <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
                            <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-red-500 shadow-[0_0_8px_rgba(239,68,68,0.9)]"></span>
                        </span>
                    </template>
                </button>

                <!-- Dropdown Notification Drawer -->
                <div 
                    x-show="open" 
                    x-transition:enter="transition ease-out duration-200"
                    x-transition:enter-start="opacity-0 scale-95 translate-y-1"
                    x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                    x-transition:leave="transition ease-in duration-150"
                    x-transition:leave-start="opacity-100 scale-100 translate-y-0"
                    x-transition:leave-end="opacity-0 scale-95 translate-y-1"
                    style="display: none;"
                    class="fixed inset-x-3 top-16 w-auto max-w-md mx-auto sm:absolute sm:inset-x-auto sm:top-auto sm:right-0 sm:mt-2 sm:w-96 sm:max-w-none sm:mx-0 rounded-2xl bg-slate-900/95 backdrop-blur-2xl border border-white/10 shadow-2xl z-50 overflow-hidden"
                >
                    <!-- Header -->
                    <div class="px-4 py-3 border-b border-white/10 flex items-center justify-between bg-slate-800/40">
                        <div class="flex items-center space-x-2">
                            <span class="text-base">🔔</span>
                            <h3 class="text-xs sm:text-sm font-bold text-white tracking-wide">Match & News Alerts</h3>
                        </div>
                        <button 
                            @click="markAsSeen()" 
                            class="text-[11px] font-semibold text-amber-400 hover:text-amber-300 transition"
                        >
                            Mark all read
                        </button>
                    </div>

                    <!-- Notification List -->
                    <div class="max-h-96 overflow-y-auto divide-y divide-white/5 scrollbar-thin scrollbar-thumb-slate-700">
                        <template x-if="notifications.length === 0">
                            <div class="p-8 text-center text-slate-400">
                                <span class="text-3xl block mb-2">🏏</span>
                                <p class="text-xs font-medium">No alerts right now</p>
                                <p class="text-[10px] text-slate-500 mt-0.5">Live toss, wickets, and breaking news will appear here.</p>
                            </div>
                        </template>

                        <template x-for="item in notifications" :key="item.uid || item.id">
                            <a 
                                :href="item.target_url || '#'" 
                                class="block p-3.5 hover:bg-white/[0.04] transition group"
                                :class="{'bg-amber-500/[0.06]': item.is_unread || (item.source !== 'user' && item.id > lastSeenId)}"
                            >
                                <div class="flex items-start space-x-3">
                                    <div class="w-8 h-8 rounded-xl bg-slate-800 border border-white/10 flex items-center justify-center shrink-0 shadow-inner group-hover:border-amber-400/40 transition">
                                        <span class="text-sm" x-text="getIcon(item.type)"></span>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <div class="flex items-center justify-between gap-1 mb-0.5">
                                            <h4 class="text-xs font-bold text-slate-100 truncate group-hover:text-amber-400 transition" x-text="item.title"></h4>
                                            <span class="text-[10px] text-slate-500 shrink-0" x-text="timeAgo(item.sent_at || item.created_at)"></span>
                                        </div>
                                        <p class="text-[11px] text-slate-400 line-clamp-2 leading-relaxed" x-text="item.body"></p>
                                        <template x-if="item.image_url">
                                            <img :src="item.image_url" alt="Banner" class="mt-2 w-full h-24 object-cover rounded-lg border border-white/5" />
                                        </template>
                                    </div>
                                </div>
                            </a>
                        </template>
                    </div>

                    <!-- Footer Link -->
                    <div class="p-2.5 bg-slate-950/60 border-t border-white/5 text-center">
                        <a href="{{ route('more') }}" wire:navigate class="text-[11px] font-semibold text-slate-400 hover:text-amber-400 transition">
                            Notification Preferences & Settings →
                        </a>
                    </div>
                </div>
            </div>

            <!-- Google Profile / Auth Button -->
            @auth
                @php
                    $walletUser = auth()->user();
                    $walletBalance = (int) ($walletUser->cric_gems ?? 0);
                    $walletStreak = (int) ($walletUser->login_streak ?? 0);
                    $walletDailyReward = min(25, max(5, max(1, $walletStreak) * 5));
                    $recentGemTxs = \App\Models\CricGemTransaction::where('user_id', $walletUser->id)
                        ->latest()
                        ->limit(10)
                        ->get();
                @endphp
                <div 
                    x-data="{
                        open: false,
                        walletOpen: false,
                        gemsBalance: {{ $walletBalance }},
                        formatGems(val) {
                            return Number(val || 0).toLocaleString('en-IN');
                        }
                    }" 
                    @cricgems-updated.window="if ($event.detail && $event.detail.balance !== undefined) { gemsBalance = Number($event.detail.balance); } else if ($event.detail && $event.detail.cric_gems !== undefined) { gemsBalance = Number($event.detail.cric_gems); }"
                    @keydown.escape.window="open = false; walletOpen = false"
                    class="flex items-center gap-2 sm:gap-2.5"
                >
                    <!-- Header Mini Wallet & Streak Pill -->
                    <button
                        type="button"
                        @click.stop="walletOpen = !walletOpen; open = false"
                        class="flex items-center gap-1.5 sm:gap-2 p-2 sm:px-2.5 sm:py-1.5 rounded-full bg-slate-900/95 hover:bg-slate-800 border border-amber-500/35 shadow-md shadow-amber-500/10 transition cursor-pointer select-none focus:outline-none"
                        title="Open CricGems Wallet"
                        aria-label="Open CricGems Wallet"
                        :aria-expanded="walletOpen.toString()"
                    >
                        <svg class="w-4 h-4 sm:w-3.5 sm:h-3.5 text-amber-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7a2 2 0 012-2h13a2 2 0 012 2v2h-4a3 3 0 000 6h4v2a2 2 0 01-2 2H5a2 2 0 01-2-2V7z" />
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 12h5" />
                        </svg>
                        <span class="hidden sm:inline-flex items-center gap-1 text-xs leading-none">
                            <span>💎</span>
                            <span class="font-black text-amber-300 tabular-nums" x-text="formatGems(gemsBalance)">{{ number_format($walletBalance) }}</span>
                        </span>

                        <span class="hidden sm:inline-flex h-3.5 w-[1px] bg-slate-700/80"></span>

                        <span class="hidden sm:inline-flex items-center gap-0.5 text-[11px] font-extrabold text-orange-400 tabular-nums">
                            <span>🔥</span>
                            <span>Day {{ $walletStreak }}</span>
                        </span>
                    </button>

                    <!-- Avatar & Account Dropdown -->
                    <div class="relative" @click.outside="open = false">
                        <button 
                            type="button" 
                            @click="open = !open; walletOpen = false" 
                            class="flex items-center gap-1.5 rounded-full p-0.5 border border-transparent hover:border-amber-400/60 transition focus:outline-none glow-gold" 
                            title="Account Menu"
                            aria-label="Account Menu"
                            :aria-expanded="open.toString()"
                        >
                            <x-user-avatar size="sm" />
                        </button>

                        <div 
                            x-show="open" 
                            x-transition:enter="transition ease-out duration-150"
                            x-transition:enter-start="opacity-0 scale-95 translate-y-1"
                            x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                            x-transition:leave="transition ease-in duration-100"
                            x-transition:leave-start="opacity-100 scale-100 translate-y-0"
                            x-transition:leave-end="opacity-0 scale-95 translate-y-1"
                            style="display: none;"
                            class="absolute right-0 mt-2 w-56 rounded-2xl bg-slate-900/95 backdrop-blur-2xl border border-white/10 shadow-2xl z-50 overflow-hidden"
                        >
                            <div class="px-4 py-3 border-b border-white/10 bg-slate-800/40">
                                <p class="text-xs font-extrabold text-white truncate">{{ $walletUser->name }}</p>
                                <p class="text-[11px] text-slate-400 truncate">{{ $walletUser->email }}</p>
                            </div>

                            <div class="p-1.5 space-y-1">
                                <a 
                                    href="{{ route('more') }}" 
                                    wire:navigate 
                                    @click="open = false"
                                    class="flex items-center gap-2.5 px-3 py-2 rounded-xl text-xs font-semibold text-slate-200 hover:text-amber-300 hover:bg-slate-800/80 transition"
                                >
                                    <span>⚙️</span>
                                    <span>Profile &amp; Settings</span>
                                </a>

                                <form method="POST" action="{{ route('logout') }}">
                                    @csrf
                                    <button 
                                        type="submit" 
                                        class="w-full flex items-center gap-2.5 px-3 py-2 rounded-xl text-xs font-semibold text-slate-200 hover:text-white hover:bg-slate-800/80 transition text-left"
                                    >
                                        <svg class="w-4 h-4 text-amber-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15m3 0l3-3m0 0l-3-3m3 3H9" />
                                        </svg>
                                        <span>Logout</span>
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>

                    <!-- Interactive Quick Wallet & Passbook History Modal -->
                    <div
                        x-show="walletOpen"
                        x-cloak
                        x-transition:enter="transition ease-out duration-200"
                        x-transition:enter-start="opacity-0"
                        x-transition:enter-end="opacity-100"
                        x-transition:leave="transition ease-in duration-150"
                        x-transition:leave-start="opacity-100"
                        x-transition:leave-end="opacity-0"
                        @click.self="walletOpen = false"
                        class="fixed inset-0 z-50 flex items-start justify-center sm:justify-end pt-16 px-3 sm:px-6 bg-black/60 backdrop-blur-xs"
                        style="display: none;"
                    >
                        <div class="w-full max-w-sm rounded-2xl bg-slate-950 border border-slate-800 shadow-2xl shadow-amber-500/15 overflow-hidden text-slate-100">
                            <!-- A. Top Wallet Hero Banner -->
                            <div class="bg-gradient-to-r from-slate-900 via-amber-950/25 to-slate-900 p-4 border-b border-slate-800/80 flex items-center justify-between">
                                <div>
                                    <p class="text-[10px] font-black uppercase tracking-widest text-amber-400/90">CRICGEMS WALLET</p>
                                    <p class="text-2xl font-black text-white tabular-nums mt-0.5">
                                        💎 <span x-text="formatGems(gemsBalance)">{{ number_format($walletBalance) }}</span>
                                    </p>
                                </div>
                                <div class="flex flex-col items-end gap-1.5">
                                    <button
                                        type="button"
                                        @click="walletOpen = false"
                                        class="w-7 h-7 rounded-lg bg-slate-900/90 hover:bg-slate-800 border border-slate-700/80 text-slate-400 hover:text-white flex items-center justify-center text-xs transition"
                                        aria-label="Close Wallet"
                                    >
                                        ✕
                                    </button>
                                    @if(!empty($walletUser->player_code))
                                        <span class="text-[10px] font-mono bg-slate-900 border border-slate-700 px-2 py-0.5 rounded-md text-slate-300">
                                            {{ $walletUser->player_code }}
                                        </span>
                                    @endif
                                </div>
                            </div>

                            <!-- B. Daily Streak Strip -->
                            <div class="px-4 py-3 bg-slate-900/60 border-b border-slate-800/80">
                                <div class="flex items-center justify-between">
                                    <span class="text-xs font-extrabold text-orange-400">🔥 Daily Login Streak: Day {{ $walletStreak }}</span>
                                    <span class="text-[11px] font-bold text-emerald-400">+{{ $walletDailyReward }} 💎/day</span>
                                </div>
                                <div class="grid grid-cols-5 gap-1.5 mt-2">
                                    @foreach([1 => 5, 2 => 10, 3 => 15, 4 => 20, 5 => 25] as $day => $reward)
                                        @php
                                            $isCompleted = $day <= min(5, $walletStreak);
                                        @endphp
                                        <div class="rounded-lg border px-1.5 py-1.5 text-center {{ $isCompleted ? 'bg-amber-500/20 border-amber-400/50 text-amber-300' : 'bg-slate-950 border-slate-800 text-slate-500' }}">
                                            <div class="text-[9px] font-bold uppercase">{{ $day === 5 ? 'D5+' : 'D' . $day }}</div>
                                            <div class="text-[10px] font-black tabular-nums">{{ $reward }}💎</div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>

                            <!-- C. CricGems Passbook / Transaction History -->
                            <div>
                                <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400 px-4 pt-3 pb-1.5">📜 Recent Gems History</p>
                                <div class="max-h-60 overflow-y-auto divide-y divide-slate-800/60 px-4">
                                    @forelse($recentGemTxs as $tx)
                                        <div class="py-2.5 flex items-center justify-between gap-3">
                                            <div class="min-w-0">
                                                <p class="text-xs font-semibold text-slate-200 line-clamp-1">{{ $tx->description }}</p>
                                                <p class="text-[10px] text-slate-500">{{ $tx->created_at?->timezone('Asia/Kolkata')->format('d M, h:i A') }}</p>
                                            </div>
                                            <div class="shrink-0 text-right">
                                                @if($tx->amount >= 0)
                                                    <span class="text-xs font-black text-emerald-400 tabular-nums">+{{ number_format($tx->amount) }} 💎</span>
                                                @else
                                                    <span class="text-xs font-black text-rose-400 tabular-nums">{{ number_format($tx->amount) }} 💎</span>
                                                @endif
                                                <span class="text-[9.5px] text-slate-500 block text-right tabular-nums">Bal: {{ number_format($tx->balance_after) }}</span>
                                            </div>
                                        </div>
                                    @empty
                                        <div class="py-6 text-center text-xs text-slate-400">
                                            No CricGems transactions yet. Play games or keep your daily streak!
                                        </div>
                                    @endforelse
                                </div>
                            </div>

                            <!-- D. Footer Actions & Legal Note -->
                            <p class="px-4 pt-2 text-[10px] text-slate-500 text-center">
                                CricGems are free virtual loyalty points with no real-world monetary value.
                            </p>
                            <div class="p-3 grid grid-cols-2 gap-2 border-t border-slate-800/80 mt-2 bg-slate-900/40">
                                <a
                                    href="{{ url('/games') }}"
                                    wire:navigate
                                    @click="walletOpen = false"
                                    class="flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl bg-amber-500/15 hover:bg-amber-500/25 border border-amber-500/35 text-[11px] font-bold text-amber-300 transition text-center"
                                >
                                    <span>🎮 Play &amp; Earn Gems</span>
                                </a>
                                <a
                                    href="{{ url('/more') }}"
                                    wire:navigate
                                    @click="walletOpen = false"
                                    class="flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl bg-slate-800/90 hover:bg-slate-800 border border-slate-700 text-[11px] font-bold text-slate-200 transition text-center"
                                >
                                    <span>👤 Full Wallet &amp; Friends</span>
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            @else
                <a href="{{ route('google.redirect') }}" class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-800/90 hover:bg-slate-800 border border-white/10 hover:border-amber-500/40 text-xs font-semibold text-slate-200 hover:text-white transition shadow-sm group">
                    <svg class="w-3.5 h-3.5 text-amber-400 group-hover:scale-110 transition-transform" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M12.545,10.239v3.821h5.445c-0.712,2.315-2.647,3.972-5.445,3.972c-3.332,0-6.033-2.701-6.033-6.032s2.701-6.032,6.033-6.032c1.498,0,2.866,0.549,3.921,1.453l2.814-2.814C17.503,2.988,15.139,2,12.545,2C7.021,2,2.543,6.477,2.543,12s4.478,10,10.002,10c8.396,0,10.249-7.85,9.426-11.761H12.545z"/>
                    </svg>
                    <span class="text-xs font-bold">Sign In</span>
                </a>
            @endauth
        </div>
    </div>
</header>

