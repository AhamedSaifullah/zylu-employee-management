<?php

use App\Http\Middleware\LimitPublicAuthAttempts;
use App\Http\Middleware\RejectEligibleBearer;
use App\Http\Middleware\RequireEligibleBearer;
use App\Http\Middleware\RequireJsonObject;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'auth.attempts' => LimitPublicAuthAttempts::class,
            'auth.guest-bearer' => RejectEligibleBearer::class,
            'auth.eligible-bearer' => RequireEligibleBearer::class,
            'json.object' => RequireJsonObject::class,
        ]);
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api', 'api/*') ? null : route('login'),
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api', 'api/*')) {
                return null;
            }

            if ($exception instanceof AuthenticationException) {
                return response()->json(['message' => 'Invalid credentials or account unavailable.'], 401);
            }

            if ($exception instanceof ValidationException) {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => (object) $exception->errors(),
                ], 422);
            }

            if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
                $status = $exception->getStatusCode();
                $message = match ($status) {
                    400 => 'Invalid JSON request body.',
                    401 => 'Invalid credentials or account unavailable.',
                    403 => 'This action is forbidden.',
                    429 => 'Too many attempts.',
                    default => (Response::$statusTexts[$status] ?? 'Request failed').'.',
                };

                return response()->json(['message' => $message], $status, $exception->getHeaders());
            }

            return response()->json(['message' => 'An unexpected error occurred.'], 500);
        });

        $exceptions->report(function (Throwable $exception) {
            if (app()->bound('request') && request()->is('api', 'api/*')) {
                Log::error('Unexpected API error.', ['exception_type' => $exception::class]);

                return false;
            }

            return null;
        });
    })->create();
