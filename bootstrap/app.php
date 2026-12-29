<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'active' => \App\Http\Middleware\EnsureActiveUser::class,
            'module' => \App\Http\Middleware\EnsureModuleAccess::class,
            'role' => \App\Http\Middleware\EnsureRoleAccess::class,
        ]);

        $middleware->preventRequestForgery(except: [
            'api/webhooks/*',
            'webhooks/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response, \Throwable $exception, Request $request) {
            if (! $request->header('X-Inertia')) {
                return $response;
            }

            if ($exception instanceof AuthenticationException) {
                return Inertia::location(route('login'));
            }

            if ($response->getStatusCode() === 419) {
                if (! $request->user()) {
                    return Inertia::location(route('login'));
                }

                return back()
                    ->with('error', 'Tu sesión o formulario expiró por inactividad. Intenta nuevamente.')
                    ->setStatusCode(303);
            }

            if ($response->getStatusCode() === 302 && in_array($request->method(), ['PUT', 'PATCH', 'DELETE'], true)) {
                $response->setStatusCode(303);
            }

            return $response;
        });
    })->create();
