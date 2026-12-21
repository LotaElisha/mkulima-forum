<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\AdminTokenCookie;
use App\Http\Middleware\AssignRequestContext;
use App\Http\Middleware\EnsureSuperadmin;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifyWebhookSignature;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        // Outside the web group: sessions live in the database, and this has
        // to answer when the database is what broke.
        then: fn () => Route::get('/health', HealthController::class)->name('health'),
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(AssignRequestContext::class);
        $middleware->web(append: [SecurityHeaders::class]);
        $middleware->api(prepend: [AdminTokenCookie::class]);
        $middleware->alias([
            'verify.webhook' => VerifyWebhookSignature::class,
            'superadmin' => EnsureSuperadmin::class,
        ]);
        // Sanctum stateful middleware removed for API-only usage
        // All API auth is done via Bearer tokens, not cookies.
        // Never redirect unauthenticated API requests to a (nonexistent)
        // login page — let them surface as 401 JSON instead.
        $middleware->redirectGuestsTo(
            fn ($request) => $request->is('api/*') ? null : '/'
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // API-only backend: always render exceptions as JSON for api/*
        // (otherwise unauthenticated requests without an Accept header try
        // to redirect to a nonexistent 'login' route and 500).
        $exceptions->shouldRenderJsonWhen(
            fn ($request) => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/v1') && ! $request->is('api/v1/*')) {
                return null;
            }

            if ($e instanceof ValidationException) {
                return null;
            }

            if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
                return response()->json([
                    'message' => 'Haipatikani.',
                    'errors' => new stdClass,
                ], 404);
            }

            $status = $e instanceof AuthenticationException
                ? 401
                : ($e instanceof HttpExceptionInterface ? $e->getStatusCode() : null);

            if ($status === null) {
                return null;
            }

            $message = $e->getMessage() !== ''
                ? $e->getMessage()
                : ($status === 401 ? 'Unauthenticated.' : 'Request failed.');

            return response()->json([
                'message' => $message,
                'errors' => new stdClass,
            ], $status);
        });
    })->create();
