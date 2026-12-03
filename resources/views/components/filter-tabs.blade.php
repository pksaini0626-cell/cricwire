@props(['activeTab' => 'live', 'liveCount' => null, 'upcomingCount' => null, 'finishedCount' => null])

<div class="flex gap-1 p-0.5 bg-[#0D1422] rounded-lg border border-[#253248]">
    <!-- Live Tab -->
    <button 
        type="button"
        @click="activeTab = 'live'" 
        :class="activeTab === 'live' ? 'bg-[#EF233C] text-white font-bold' : 'text-[#94A3B8] hover:text-[#F8FAFC] hover:bg-[#172337] font-semibold'"
        class="relative flex items-center justify-center gap-1.5 py-1.5 px-3 rounded-md text-xs transition-all duration-100"
    >
        <span class="relative flex h-1.5 w-1.5">
            <span :class="activeTab === 'live' ? 'bg-white' : 'bg-[#EF233C]'" class="animate-ping absolute inline-flex h-full w-full rounded-full opacity-75"></span>
            <span :class="activeTab === 'live' ? 'bg-white' : 'bg-[#EF233C]'" class="relative inline-flex rounded-full h-1.5 w-1.5"></span>
        </span>
        <span>Live</span>
        @if(!is_null($liveCount) && $liveCount > 0)
            <span :class="activeTab === 'live' ? 'bg-white/25 text-white' : 'bg-[#172337] text-[#94A3B8]'" class="text-[9px] px-1 py-px font-bold rounded">
                {{ $liveCount }}
            </span>
        @endif
    </button>

    <!-- Upcoming Tab -->
    <button 
        type="button"
        @click="activeTab = 'upcoming'" 
        :class="activeTab === 'upcoming' ? 'bg-amber-500 text-slate-950 font-bold' : 'text-[#94A3B8] hover:text-[#F8FAFC] hover:bg-[#172337] font-semibold'"
        class="relative flex items-center justify-center gap-1.5 py-1.5 px-3 rounded-md text-xs transition-all duration-100"
    >
        <span>Upcoming</span>
    </button>

    <!-- Finished Tab -->
    <button 
        type="button"
        @click="activeTab = 'finished'" 
        :class="activeTab === 'finished' ? 'bg-[#172337] text-[#F8FAFC] font-bold' : 'text-[#94A3B8] hover:text-[#F8FAFC] hover:bg-[#172337] font-semibold'"
        class="relative flex items-center justify-center gap-1.5 py-1.5 px-3 rounded-md text-xs transition-all duration-100"
    >
        <span>Finished</span>
    </button>
</div>
