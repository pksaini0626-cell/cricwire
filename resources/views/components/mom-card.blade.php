@props(['momText' => ''])

@if($momText !== '')
    <section class="rounded-xl bg-[#111B2B] border border-amber-500/30 px-3.5 py-2.5 flex items-center justify-between gap-2 text-xs">
        <span class="text-slate-400">🏆 Man of the Match</span>
        <span class="text-amber-400 font-medium truncate">{{ $momText }}</span>
    </section>
@endif
