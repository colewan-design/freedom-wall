<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // The Android app's API (/api/v1). See mobile-app-plan.md.
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            \App\Http\Middleware\CountUniqueVisit::class,
        ]);

        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureUserIsAdmin::class,
            'student' => \App\Http\Middleware\EnsureUserIsStudent::class,
            'device' => \App\Http\Middleware\AuthenticateDevice::class,
            'idempotent' => \App\Http\Middleware\IdempotentRequests::class,
            'moderator' => \App\Http\Middleware\EnsureModeratorDevice::class,
            'api-data' => \App\Http\Middleware\WrapApiData::class,
        ]);

        // The rate limiters count app requests per phone, so the phone has to
        // be known before any limiter runs.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\ThrottleRequests::class,
            prepend: \App\Http\Middleware\AuthenticateDevice::class,
        );

        // Students and moderators share the one `web` session, so the `guest`
        // middleware has to send each of them somewhere that actually exists.
        // Laravel's default target is `/dashboard`, which this app only serves
        // under the `admin` prefix — without this, a signed-in visitor who
        // opens a login page gets a 404 instead of their own home page.
        $middleware->redirectUsersTo(fn (Request $request) => $request->user()?->role === 'admin'
            ? route('admin.dashboard')
            : route('wall'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The app always wants JSON, even from a page that would otherwise
        // render HTML or redirect.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // The default 404 message names the model class and id. The app shows
        // the message to the student, so say it in words instead.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => "That isn't here any more."], 404);
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(
                    ['message' => 'Slow down a little and try again in a moment.'],
                    429,
                    $e->getHeaders(),
                );
            }
        });
    })->create();
