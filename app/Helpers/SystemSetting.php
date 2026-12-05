<?php

namespace App\Helpers;

use App\Support\LiveEngineConfig;

class SystemSetting
{
    /**
     * Determine whether market rates, sessions, and odds are enabled.
     */
    public static function isMarketRatesEnabled(): bool
    {
        try {
            return LiveEngineConfig::isMarketRatesEnabled();
        } catch (\Throwable $e) {
            return false;
        }
    }
}

