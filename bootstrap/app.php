<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(
            // \App\Http\Middleware\CrawlerApiShield::class,
        );
        $middleware->prepend(
            // \App\Http\Middleware\HandleSeoRedirects::class,
        );
        $middleware->web(append: [
            \App\Http\Middleware\CaptureReferralCode::class,
            \App\Http\Middleware\TrackSiteVisitors::class,
            \App\Http\Middleware\TrackPageViews::class,
        ]);
    })
    ->withTrustProxies(fn () => true)
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
