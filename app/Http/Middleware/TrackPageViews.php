<?php

namespace App\Http\Middleware;

use App\Models\AnalyticsEvent;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class TrackPageViews
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($this->shouldTrack($request, $response)) {
            try {
                AnalyticsEvent::create([
                    'event_type' => 'page_view',
                    'url' => Str::limit($request->getPathInfo(), 500, ''),
                    'route_name' => $request->route()?->getName(),
                    'user_id' => $request->user()?->id,
                    'session_id' => $request->hasSession() ? $request->session()->getId() : null,
                    'ip_address' => $request->ip(),
                    'referrer' => Str::limit((string) $request->headers->get('referer'), 500, '') ?: null,
                    'user_agent' => Str::limit((string) $request->userAgent(), 500, '') ?: null,
                    'created_at' => now(),
                ]);
            } catch (Throwable) {
                // Never let analytics tracking break page responses
            }
        }

        return $response;
    }

    protected function shouldTrack(Request $request, Response $response): bool
    {
        if (! $request->isMethod('GET') || $request->ajax() || $request->expectsJson()) {
            return false;
        }

        if ($response->getStatusCode() >= 400) {
            return false;
        }

        if ($request->is('admin', 'admin/*', 'livewire', 'livewire/*', 'api', 'api/*', 'live-data', 'live-data/*', 'filament', 'filament/*', 'up', 'analytics/*')) {
            return false;
        }

        if ($request->attributes->get('is_search_crawler') || app()->bound('crawler_read_only_mode')) {
            return false;
        }

        $ua = strtolower((string) $request->userAgent());
        if ($ua === '' || Str::contains($ua, ['bot', 'crawl', 'spider', 'slurp', 'curl', 'wget', 'python-requests', 'headless'])) {
            return false;
        }

        return true;
    }
}
