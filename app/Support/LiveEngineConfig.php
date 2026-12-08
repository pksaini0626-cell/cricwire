<?php

namespace App\Support;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Cache;

class LiveEngineConfig
{
    protected const CACHE_PREFIX = 'app_settings:';
    protected const CACHE_TTL = 3600; // 1 hour

    /**
     * Check if background live poller is enabled.
     */
    public static function isEnabled(): bool
    {
        $val = self::get('live_engine_enabled', '1');
        return filter_var($val, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Single global live poll interval in seconds (default 10s).
     */
    public static function singleLiveIntervalSeconds(): int
    {
        $val = self::get('single_live_poll_interval', null);
        if ($val === null) {
            $legacy = self::get('poll_interval_t20', null);
            $val = $legacy !== null ? (int) $legacy : 10;
        }
        return max(3, min(300, (int) $val));
    }

    /**
     * Idle check interval in minutes when no live matches exist (default 15m).
     */
    public static function idleCheckIntervalMinutes(): int
    {
        $val = (int) self::get('idle_check_interval_minutes', 15);
        return max(1, min(1440, $val));
    }

    /**
     * Whether daily auto-OFF/ON schedule is enabled (default true).
     */
    public static function isScheduleEnabled(): bool
    {
        return filter_var(self::get('poller_schedule_enabled', '1'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Daily OFF start time in HH:MM (IST, default 00:00).
     */
    public static function scheduleOffStart(): string
    {
        return (string) self::get('poller_off_start', '00:00');
    }

    /**
     * Daily OFF end time in HH:MM (IST, default 09:00).
     */
    public static function scheduleOffEnd(): string
    {
        return (string) self::get('poller_off_end', '09:00');
    }

    /**
     * OFF mode: 'idle' (1 call/hr) or 'full_off' (0 calls). Default 'idle'.
     */
    public static function scheduleOffMode(): string
    {
        $mode = (string) self::get('poller_off_mode', 'idle');
        return in_array($mode, ['idle', 'full_off'], true) ? $mode : 'idle';
    }

    /**
     * Days of week (lowercase 3-letter: mon..sun) when schedule applies.
     *
     * @return array<int, string>
     */
    public static function scheduleDays(): array
    {
        $raw = self::get('poller_schedule_days', '["mon","tue","wed","thu","fri","sat","sun"]');
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string) $raw, true);
        if (is_array($decoded) && count($decoded) > 0) {
            return array_values(array_map('strtolower', $decoded));
        }
        return ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    }

    /**
     * Check if manual Force ON override is currently active.
     */
    public static function isForceOnActive(): bool
    {
        try {
            $until = Cache::get('cricket:poller:force_on_until');
            if (!$until) {
                return false;
            }
            return \Carbon\Carbon::parse($until, 'Asia/Kolkata')->isFuture();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Activate manual Force ON override for N hours (default 2).
     */
    public static function activateForceOn(int $hours = 2): \Carbon\Carbon
    {
        $until = now('Asia/Kolkata')->addHours($hours);
        Cache::put('cricket:poller:force_on_until', $until->toIso8601String(), $hours * 3600);
        return $until;
    }

    /**
     * Check if current IST time falls inside the configured daily OFF window.
     */
    public static function isInOffWindow(?\Carbon\Carbon $nowIst = null): bool
    {
        if (!self::isScheduleEnabled()) {
            return false;
        }

        $nowIst = $nowIst ? $nowIst->copy()->setTimezone('Asia/Kolkata') : now('Asia/Kolkata');
        $todayKey = strtolower($nowIst->format('D'));
        if (!in_array($todayKey, self::scheduleDays(), true)) {
            return false;
        }

        $start = self::scheduleOffStart();
        $end = self::scheduleOffEnd();
        $currentHm = $nowIst->format('H:i');

        if ($start === $end) {
            return false;
        }

        if ($start < $end) {
            return $currentHm >= $start && $currentHm < $end;
        }

        // Crosses midnight (e.g., 23:00 to 07:00)
        return $currentHm >= $start || $currentHm < $end;
    }

    /**
     * Ensure default poller settings rows exist in DB (migrating legacy interval once if present).
     */
    public static function ensurePollerDefaults(): void
    {
        try {
            if (AppSetting::where('key', 'single_live_poll_interval')->doesntExist()) {
                $legacy = AppSetting::where('key', 'poll_interval_t20')->value('value');
                $defaultInterval = $legacy !== null ? (string) max(3, min(300, (int) $legacy)) : '10';
                self::set('single_live_poll_interval', $defaultInterval);
            }

            $defaults = [
                'live_engine_enabled' => '1',
                'idle_check_interval_minutes' => '15',
                'poller_schedule_enabled' => '1',
                'poller_off_start' => '00:00',
                'poller_off_end' => '09:00',
                'poller_off_mode' => 'idle',
                'poller_schedule_days' => json_encode(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']),
            ];

            foreach ($defaults as $key => $val) {
                if (AppSetting::where('key', $key)->doesntExist()) {
                    self::set($key, $val);
                }
            }
        } catch (\Throwable $e) {
            // Ignore DB errors during bootstrap
        }
    }

    /**
     * Daily API call limit / safety cap
     */
    public static function dailyApiCallLimit(): int
    {
        $val = (int) self::get('daily_api_call_limit', 4800);
        return max(100, $val);
    }

    /**
     * Check if market rates and session odds are enabled (Safe-Mode toggle).
     */
    public static function isMarketRatesEnabled(): bool
    {
        $val = self::get('show_market_rates_and_session', '1');
        return filter_var($val, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Get configured polling interval in seconds (clamped between 1 and 120s, default 30s).
     */
    public static function pollingInterval(): int
    {
        $val = (int) self::get('polling_interval_seconds', 30);
        return max(1, min(120, $val));
    }

    /**
     * Get configured Google Analytics 4 (GA4) Measurement ID.
     */
    public static function ga4MeasurementId(): ?string
    {
        $id = trim((string) self::get('ga4_measurement_id', ''));

        return $id !== '' ? $id : null;
    }

    /**
     * Retrieve all active social media links with visibility toggles.
     */
    public static function getActiveSocialLinks(): array
    {
        $platforms = [
            'telegram' => [
                'name' => 'Telegram',
                'icon' => 'telegram',
                'url' => (string) self::get('social_telegram_url', 'https://t.me/cricwireofficial'),
                'enabled' => filter_var(self::get('social_telegram_enabled', '1'), FILTER_VALIDATE_BOOLEAN),
                'color' => 'from-sky-500 to-blue-600',
            ],
            'instagram' => [
                'name' => 'Instagram',
                'icon' => 'instagram',
                'url' => (string) self::get('social_instagram_url', 'https://instagram.com/cricwire.in'),
                'enabled' => filter_var(self::get('social_instagram_enabled', '0'), FILTER_VALIDATE_BOOLEAN),
                'color' => 'from-pink-500 via-rose-500 to-yellow-500',
            ],
            'twitter' => [
                'name' => 'X (Twitter)',
                'icon' => 'twitter',
                'url' => (string) self::get('social_twitter_url', 'https://x.com/cricwire'),
                'enabled' => filter_var(self::get('social_twitter_enabled', '0'), FILTER_VALIDATE_BOOLEAN),
                'color' => 'from-slate-700 to-slate-900',
            ],
            'youtube' => [
                'name' => 'YouTube',
                'icon' => 'youtube',
                'url' => (string) self::get('social_youtube_url', 'https://www.youtube.com/@cricwire.official'),
                'enabled' => filter_var(self::get('social_youtube_enabled', '0'), FILTER_VALIDATE_BOOLEAN),
                'color' => 'from-red-600 to-rose-700',
            ],
            'facebook' => [
                'name' => 'Facebook',
                'icon' => 'facebook',
                'url' => (string) self::get('social_facebook_url', 'https://facebook.com/cricwire'),
                'enabled' => filter_var(self::get('social_facebook_enabled', '0'), FILTER_VALIDATE_BOOLEAN),
                'color' => 'from-blue-600 to-indigo-700',
            ],
        ];

        return array_filter($platforms, function ($platform) {
            return $platform['enabled'] && !empty(trim($platform['url']));
        });
    }

    /**
     * Get a setting by key from cache or database.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        return Cache::remember(self::CACHE_PREFIX . $key, self::CACHE_TTL, function () use ($key, $default) {
            try {
                $setting = AppSetting::where('key', $key)->first();
                return $setting !== null && $setting->value !== null ? $setting->value : $default;
            } catch (\Throwable $e) {
                return $default;
            }
        });
    }

    /**
     * Set a setting in database and clear its cache.
     */
    public static function set(string $key, mixed $value): void
    {
        AppSetting::updateOrCreate(
            ['key' => $key],
            ['value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value]
        );

        self::clearCache($key);
    }

    /**
     * Clear cached setting key.
     */
    public static function clearCache(?string $key = null): void
    {
        if ($key) {
            Cache::forget(self::CACHE_PREFIX . $key);
        } else {
            Cache::forget(self::CACHE_PREFIX . 'live_engine_enabled');
            Cache::forget(self::CACHE_PREFIX . 'poll_interval_t20');
            Cache::forget(self::CACHE_PREFIX . 'poll_interval_odi');
            Cache::forget(self::CACHE_PREFIX . 'poll_interval_test');
            Cache::forget(self::CACHE_PREFIX . 'daily_api_call_limit');
            Cache::forget(self::CACHE_PREFIX . 'show_market_rates_and_session');
            Cache::forget(self::CACHE_PREFIX . 'polling_interval_seconds');
            Cache::forget(self::CACHE_PREFIX . 'social_facebook_url');
            Cache::forget(self::CACHE_PREFIX . 'social_facebook_enabled');
            Cache::forget(self::CACHE_PREFIX . 'social_twitter_url');
            Cache::forget(self::CACHE_PREFIX . 'social_twitter_enabled');
            Cache::forget(self::CACHE_PREFIX . 'social_instagram_url');
            Cache::forget(self::CACHE_PREFIX . 'social_instagram_enabled');
            Cache::forget(self::CACHE_PREFIX . 'social_telegram_url');
            Cache::forget(self::CACHE_PREFIX . 'social_telegram_enabled');
            Cache::forget(self::CACHE_PREFIX . 'social_youtube_url');
            Cache::forget(self::CACHE_PREFIX . 'social_youtube_enabled');
            Cache::forget(self::CACHE_PREFIX . 'ga4_measurement_id');
        }
    }
}
