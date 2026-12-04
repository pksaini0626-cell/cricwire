<?php

namespace App\Filament\Widgets;

use App\Models\FinishedMatch;
use App\Services\Cricket\ApiCricketService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Redis;

class ApiQuotaStatsWidget extends BaseWidget
{
    protected static ?string $pollingInterval = '15s';

    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $telemetry = ApiCricketService::getQuotaTelemetry();

        $used = (int) ($telemetry['used_today'] ?? 0);
        $limit = (int) ($telemetry['daily_limit'] ?? 8000);
        $remaining = (int) ($telemetry['remaining_today'] ?? max(0, $limit - $used));
        $percent = (float) ($telemetry['usage_percent'] ?? 0);
        $lastEndpoint = $telemetry['last_endpoint'] ?? null;
        $lastCallAt = $telemetry['last_call_at'] ?? null;

        $usedColor = match (true) {
            $percent >= 90 => 'danger',
            $percent >= 70 => 'warning',
            default => 'success',
        };

        $liveCount = 0;
        try {
            $rawLive = Redis::get('cricket:redis:live_matches');
            if (is_string($rawLive) && $rawLive !== '') {
                $decoded = json_decode($rawLive, true);
                if (is_array($decoded)) {
                    $liveCount = count($decoded);
                }
            }
        } catch (\Throwable $e) {
            $liveCount = 0;
        }

        $archivedCount = 0;
        try {
            $archivedCount = FinishedMatch::count();
        } catch (\Throwable $e) {
            $archivedCount = 0;
        }

        return [
            Stat::make('Active API Plan', 'api-cricket.com')
                ->description('8,000 Calls / Day Plan • Active')
                ->descriptionIcon('heroicon-m-check-badge')
                ->color('success'),

            Stat::make('Daily Used Quota', number_format($used) . ' / ' . number_format($limit))
                ->description("{$percent}% used today" . ($lastEndpoint ? " • Last: {$lastEndpoint}" : ''))
                ->color($usedColor),

            Stat::make('API Pending Calls', number_format($remaining))
                ->description('Resets daily at 12:00 AM IST' . ($lastCallAt ? " • Updated {$lastCallAt}" : ''))
                ->color($remaining > 1000 ? 'success' : 'info'),

            Stat::make('Live Engine & Archive', "{$liveCount} Live in Redis")
                ->description(number_format($archivedCount) . ' archived in DB')
                ->color($liveCount > 0 ? 'success' : 'gray'),
        ];
    }
}
