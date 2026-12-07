<?php

use App\Http\Middleware\EnsureDeveloperApiKey;
use App\Http\Middleware\EnsureDeveloperApiScope;
use App\Http\Middleware\EnsureIpIsNotBlocked;
use App\Http\Middleware\AuthenticateCustomerToken;
use App\Http\Middleware\EnsureCustomerAccountReady;
use App\Http\Middleware\EnsureProfileComplete;
use App\Http\Middleware\EnsureTwoFactorEnabled;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsurePendingAuthentication;
use App\Http\Middleware\LogDeveloperApiRequest;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'developer.api.key' => EnsureDeveloperApiKey::class,
            'developer.api.scope' => EnsureDeveloperApiScope::class,
            'developer.api.log' => LogDeveloperApiRequest::class,
            'customer.token' => AuthenticateCustomerToken::class,
            'customer.ready' => EnsureCustomerAccountReady::class,
            'profile.complete' => EnsureProfileComplete::class,
            'two.factor' => EnsureTwoFactorEnabled::class,
            'admin' => EnsureAdmin::class,
            'pending.auth' => EnsurePendingAuthentication::class,
        ]);

        $middleware->appendToGroup('api', [
            EnsureIpIsNotBlocked::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })
    ->create();
