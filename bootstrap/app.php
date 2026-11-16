<?php

use App\Http\Middleware\ResolveClerkUser;
use App\Http\Middleware\SetLocaleMiddleware;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => route('home'));

        // Trust loopback and private Docker container subnets (Host Nginx -> Docker web -> app)
        // Avoids trusting arbitrary external proxy headers from untrusted clients
        $middleware->trustProxies(
            at: explode(',', env('TRUSTED_PROXIES', '127.0.0.1,172.16.0.0/12,10.0.0.0/8,192.168.0.0/16'))
        );

        $middleware->encryptCookies(except: [
            '__session',
        ]);

        $middleware->web(append: [
            SetLocaleMiddleware::class,
            ResolveClerkUser::class,
        ]);
        $middleware->priority([
            SetLocaleMiddleware::class,
            ResolveClerkUser::class,
            Authenticate::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
