<?php

namespace App\Http\Controllers;

use App\Models\AnalyticsEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AnalyticsController extends Controller
{
    /**
     * Record a client-side click event.
     */
    public function trackClick(Request $request): JsonResponse
    {
        $data = $request->validate([
            'url' => ['required', 'string', 'max:500'],
            'target' => ['nullable', 'string', 'max:255'],
        ]);

        AnalyticsEvent::create([
            'event_type' => 'click',
            'url' => Str::limit($data['url'], 500, ''),
            'target' => isset($data['target']) ? Str::limit($data['target'], 255, '') : null,
            'user_id' => $request->user()?->id,
            'session_id' => $request->hasSession() ? $request->session()->getId() : null,
            'ip_address' => $request->ip(),
            'referrer' => Str::limit((string) $request->headers->get('referer'), 500, '') ?: null,
            'user_agent' => Str::limit((string) $request->userAgent(), 500, '') ?: null,
            'created_at' => now(),
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * Return today's and overall page view & click analytics.
     */
    public function summary(Request $request): JsonResponse
    {
        $tz = config('app.timezone', 'Asia/Kolkata');
        $todayStart = Carbon::now($tz)->startOfDay()->utc();
        $todayEnd = Carbon::now($tz)->endOfDay()->utc();

        $todayBase = AnalyticsEvent::whereBetween('created_at', [$todayStart, $todayEnd]);

        $todayPageViews = (clone $todayBase)->where('event_type', 'page_view')->count();
        $todayClicks = (clone $todayBase)->where('event_type', 'click')->count();
        $uniqueVisitorsToday = (clone $todayBase)->whereNotNull('session_id')->distinct('session_id')->count('session_id');
        $loggedInToday = (clone $todayBase)->whereNotNull('user_id')->distinct('user_id')->count('user_id');

        $totalPageViews = AnalyticsEvent::where('event_type', 'page_view')->count();
        $totalClicks = AnalyticsEvent::where('event_type', 'click')->count();

        $topPagesToday = (clone $todayBase)
            ->where('event_type', 'page_view')
            ->select('url', DB::raw('COUNT(*) as views'))
            ->groupBy('url')
            ->orderByDesc('views')
            ->limit(15)
            ->get();

        $topClicksToday = (clone $todayBase)
            ->where('event_type', 'click')
            ->whereNotNull('target')
            ->select('target', DB::raw('COUNT(*) as clicks'))
            ->groupBy('target')
            ->orderByDesc('clicks')
            ->limit(15)
            ->get();

        $topReferrersToday = (clone $todayBase)
            ->where('event_type', 'page_view')
            ->whereNotNull('referrer')
            ->select('referrer', DB::raw('COUNT(*) as visits'))
            ->groupBy('referrer')
            ->orderByDesc('visits')
            ->limit(10)
            ->get();

        $hourlyToday = (clone $todayBase)
            ->select(
                DB::raw('HOUR(created_at) as hour'),
                DB::raw("SUM(CASE WHEN event_type = 'page_view' THEN 1 ELSE 0 END) as page_views"),
                DB::raw("SUM(CASE WHEN event_type = 'click' THEN 1 ELSE 0 END) as clicks")
            )
            ->groupBy('hour')
            ->orderBy('hour')
            ->get();

        return response()->json([
            'date' => Carbon::now($tz)->toDateString(),
            'today' => [
                'page_views' => $todayPageViews,
                'clicks' => $todayClicks,
                'unique_visitors' => $uniqueVisitorsToday,
                'logged_in_users' => $loggedInToday,
            ],
            'totals' => [
                'page_views' => $totalPageViews,
                'clicks' => $totalClicks,
            ],
            'top_pages_today' => $topPagesToday,
            'top_clicks_today' => $topClicksToday,
            'top_referrers_today' => $topReferrersToday,
            'hourly_today' => $hourlyToday,
        ]);
    }
}
