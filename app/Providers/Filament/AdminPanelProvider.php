<?php

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Filament\Widgets;
use Illuminate\Support\HtmlString;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->brandName('Cricwire')
            ->brandLogo(asset('images/cricwire-logo.png'))
            ->darkModeBrandLogo(asset('images/cricwire-logo.png'))
            ->brandLogoHeight('2.25rem')
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Pages\Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                \App\Filament\Widgets\ApiQuotaStatsWidget::class,
                \App\Filament\Widgets\LiveTrafficStatsWidget::class,
                Widgets\AccountWidget::class,
                Widgets\FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): HtmlString => new HtmlString(<<<'HTML'
<style>
    /* Compact, clear typography across admin */
    .fi-header-heading {
        font-size: 1.25rem !important;
        line-height: 1.65rem !important;
        font-weight: 600 !important;
    }
    .fi-section-header-heading {
        font-size: 0.95rem !important;
        line-height: 1.35rem !important;
    }
    .fi-wi-stats-overview-stat-value {
        font-size: 1.35rem !important;
        line-height: 1.75rem !important;
    }
    .fi-fo-field-wrp-label label,
    .fi-ta-header-cell-label {
        font-size: 0.8125rem !important;
    }

    /* Responsive data tables for mobile */
    .fi-ta-content {
        overflow-x: auto !important;
        -webkit-overflow-scrolling: touch;
    }

    @media (max-width: 768px) {
        .fi-main {
            padding-left: 0.75rem !important;
            padding-right: 0.75rem !important;
        }
        .fi-header-heading {
            font-size: 1.1rem !important;
        }
        .fi-section-content {
            padding: 0.875rem !important;
        }
        .fi-ta-cell,
        .fi-ta-header-cell {
            padding-left: 0.625rem !important;
            padding-right: 0.625rem !important;
            white-space: nowrap;
        }
        .fi-ta-actions {
            flex-wrap: nowrap !important;
            gap: 0.25rem !important;
        }
        /* Easier news posting on mobile */
        .fi-fo-rich-editor trix-editor,
        .fi-fo-rich-editor [contenteditable="true"] {
            min-height: 240px !important;
            font-size: 15px !important;
            line-height: 1.6 !important;
        }
        .fi-form-actions {
            position: sticky;
            bottom: 0;
            z-index: 20;
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(6px);
            padding: 0.75rem 0 !important;
            border-top: 1px solid rgba(148, 163, 184, 0.25);
        }
        .dark .fi-form-actions {
            background: rgba(15, 23, 42, 0.95);
        }
    }
</style>
HTML)
            );
    }
}
