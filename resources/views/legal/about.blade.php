@extends('components.layouts.app')

@section('content')
<div class="min-h-screen bg-slate-950 text-slate-100 font-sans antialiased pb-24 selection:bg-amber-500 selection:text-black flex flex-col justify-between">
    <div>
        <x-header />

        <main class="max-w-4xl mx-auto px-4 sm:px-6 py-8 sm:py-10">
            <!-- Breadcrumbs / Top Indicator -->
            <div class="border-b border-slate-800 pb-5 mb-8">
                <div class="flex items-center gap-2 text-xs font-black uppercase tracking-widest text-amber-400">
                    <a href="{{ route('home') }}" wire:navigate class="hover:underline text-slate-400">Home</a>
                    <span>/</span>
                    <span>About Us</span>
                </div>
                <h1 class="text-2xl sm:text-4xl font-black text-white mt-2 tracking-tight">About Cricwire</h1>
                <p class="text-xs text-slate-400 mt-2">Ultra-Fast Live Cricket Line &amp; Modern Cricket Media Platform</p>
            </div>

            <div class="space-y-8 text-slate-300 text-sm leading-relaxed">
                
                <!-- BRAND HERO / STORY -->
                <div class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-slate-900 via-slate-900/90 to-amber-950/20 border border-slate-800 p-6 sm:p-8">
                    <div class="relative z-10 max-w-2xl space-y-4">
                        <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold bg-amber-500/10 border border-amber-500/30 text-amber-400">
                            🏏 Your Cricket Companion
                        </span>
                        <h2 class="text-xl sm:text-3xl font-extrabold text-white leading-tight">
                            Your Cricket Companion
                        </h2>
                        <p class="text-slate-300 text-sm sm:text-base leading-relaxed">
                            Cricwire (<a href="https://cricwire.in/" class="text-amber-400 hover:underline">cricwire.in</a>) is a cricket information and statistics platform built by cricket fans, for cricket fans. We are frustrated by bloated, sluggish sports apps, so we created Cricwire with a simple goal: deliver fast, accurate, and clean cricket updates without unnecessary clutter.
                        </p>
                    </div>
                </div>

                <!-- KEY PILLARS -->
                <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
                    <!-- Pillar 1 -->
                    <div class="bg-slate-900/60 border border-slate-800/80 rounded-2xl p-5 hover:border-amber-500/40 transition">
                        <div class="w-10 h-10 rounded-xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-xl mb-3">
                            ⚡
                        </div>
                        <h3 class="text-base font-bold text-white mb-2">Fast Cricket Updates</h3>
                        <p class="text-xs text-slate-400 leading-relaxed">
                            We provide real-time cricket scores, ball-by-ball commentary, and match status across international, T20 league, and domestic matches. Our focus is on speed and accuracy so you never miss a moment of the action.
                        </p>
                    </div>

                    <!-- Pillar 2 -->
                    <div class="bg-slate-900/60 border border-slate-800/80 rounded-2xl p-5 hover:border-amber-500/40 transition">
                        <div class="w-10 h-10 rounded-xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-xl mb-3">
                            📊
                        </div>
                        <h3 class="text-base font-bold text-white mb-2">Comprehensive Match Data</h3>
                        <p class="text-xs text-slate-400 leading-relaxed">
                            Access detailed scorecards, partnership breakdowns, run-rate trajectories, bowling figures, and historical head-to-head statistics. Whether it's the ICC World Cup, IPL, BBL, or Women's cricket, Cricwire brings you complete coverage.
                        </p>
                    </div>

                    <!-- Pillar 3 -->
                    <div class="bg-slate-900/60 border border-slate-800/80 rounded-2xl p-5 hover:border-amber-500/40 transition">
                        <div class="w-10 h-10 rounded-xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-xl mb-3">
                            📰
                        </div>
                        <h3 class="text-base font-bold text-white mb-2">News &amp; Fan Engagement</h3>
                        <p class="text-xs text-slate-400 leading-relaxed">
                            Read curated cricket journalism, tournament insights, match previews, and participate in fan polls to share your opinion on match outcomes and player performances. All polls are for entertainment and fan engagement only.
                        </p>
                    </div>
                </div>

                <!-- OUR MISSION -->
                <section class="space-y-3 bg-slate-900/40 border border-slate-800/80 rounded-2xl p-5 sm:p-6">
                    <h2 class="text-lg font-bold text-white uppercase tracking-wider flex items-center gap-2">
                        <span class="text-amber-400">🎯</span> Our Mission
                    </h2>
                    <p class="text-slate-300">
                        Our mission is to empower cricket fans worldwide with honest, fast, and accessible match data. We believe cricket information should be free from spam and deceptive gambling advertisements. Cricwire is committed to providing a clean, responsive experience on both mobile and web.
                    </p>
                </section>

                <!-- EDITORIAL INDEPENDENCE & ETHICS -->
                <section class="space-y-3 bg-slate-900/40 border border-slate-800/80 rounded-2xl p-5 sm:p-6">
                    <h2 class="text-lg font-bold text-white uppercase tracking-wider flex items-center gap-2">
                        <span class="text-amber-400">🛡️</span> Editorial Independence &amp; Fair Play
                    </h2>
                    <p class="text-slate-300">
                        Cricwire is strictly a sports information, journalism, and statistics portal. We do not operate any betting or real-money gaming operations. We are committed to ethical sports reporting. All third-party team marks, competition trademarks, and player names belong to their respective copyright owners and are used in accordance with Fair Use guidelines for sports commentary and news reporting.
                    </p>
                </section>

                <!-- DISCLAIMER -->
                <section class="space-y-3 bg-slate-900/40 border border-slate-800/80 rounded-2xl p-5 sm:p-6">
                    <p class="text-xs sm:text-sm text-slate-400">
                        <strong class="text-slate-200">Disclaimer:</strong> Cricwire is an independent cricket information platform. We are not affiliated with any cricket board, league, or broadcaster. All match data is sourced from third-party providers and is presented for informational purposes only.
                    </p>
                </section>

                <!-- CONTACT / CONNECT -->
                <section class="space-y-3 pt-6 border-t border-slate-800">
                    <h2 class="text-lg font-bold text-white uppercase tracking-wider flex items-center gap-2">
                        <span class="text-amber-400">📬</span> Connect With Our Team
                    </h2>
                    <p class="text-xs sm:text-sm text-slate-400">
                        Have editorial tips, feature requests, partnership inquiries, or general feedback? We'd love to hear from you:
                    </p>
                    <div class="flex flex-wrap gap-3 pt-1">
                        <a href="mailto:team@cricwire.in" class="inline-flex items-center gap-2 bg-slate-900 border border-slate-800 hover:border-amber-500/50 rounded-xl px-4 py-3 text-xs sm:text-sm font-mono text-amber-400 transition">
                            <span>✉️</span>
                            <span>team@cricwire.in</span>
                        </a>
                        <a href="{{ route('home') }}" wire:navigate class="inline-flex items-center gap-2 bg-slate-900 border border-slate-800 hover:border-amber-500/50 rounded-xl px-4 py-3 text-xs sm:text-sm font-semibold text-slate-300 hover:text-white transition">
                            <span>🏏</span>
                            <span>Explore Live Matches</span>
                        </a>
                    </div>
                </section>

            </div>
        </main>
    </div>

    <x-footer />
    <x-bottom-nav activeTab="more" />
</div>
@endsection

