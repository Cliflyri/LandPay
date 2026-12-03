<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: fn () => require base_path('routes/public-payments.php'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: ['webhooks/*']);
        $middleware->redirectGuestsTo(
            fn (Request $request): string => $request->is('portal', 'portal/*') ? route('portal.login') : route('admin.login')
        );
        $middleware->redirectUsersTo(
            fn (Request $request): string => $request->is('portal', 'portal/*') ? route('portal.dashboard') : route('admin.dashboard')
        );
        $middleware->alias([
            'portal.enabled' => \App\Http\Middleware\EnsurePortalAccountIsEnabled::class,
            'portal.read-only' => \App\Http\Middleware\EnsurePortalImpersonationIsReadOnly::class,
            'square.payment-csp' => \App\Http\Middleware\SquarePaymentContentSecurityPolicy::class,
            'secure.invoice' => \App\Http\Middleware\EnsureSecureInvoiceAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*', 'pay/*') || $request->expectsJson(),
        );
    })->create();
