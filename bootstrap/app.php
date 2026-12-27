<?php

use App\Exceptions\Api\ApiException;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\EnsureMinimumAppVersion;
use App\Http\Middleware\LogRoute;
use App\Http\Middleware\RateLimitUploads;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\AuthenticateWithBasicAuth;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\SetCacheHeaders;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Global middleware
        $middleware->use([
            TrustProxies::class,
            HandleCors::class,
            PreventRequestsDuringMaintenance::class,
            ValidatePostSize::class,
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
        ]);

        // Trust all proxies (deployed behind a load balancer).
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_AWS_ELB,
        );

        // Web middleware group
        $middleware->web(append: [
            'throttle:global-web',
        ]);

        // API middleware group
        $middleware->api(append: [
            EnsureMinimumAppVersion::class,
            RateLimitUploads::class,
        ]);

        // Middleware aliases
        $middleware->alias([
            'auth' => Authenticate::class,
            'auth.basic' => AuthenticateWithBasicAuth::class,
            'cache.headers' => SetCacheHeaders::class,
            'can' => Authorize::class,
            'password.confirm' => RequirePassword::class,
            'signed' => ValidateSignature::class,
            'throttle' => ThrottleRequests::class,
            'verified' => EnsureEmailIsVerified::class,
            'logku' => LogRoute::class,
            'upload.limiter' => RateLimitUploads::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Log API errors with context
        $exceptions->reportable(function (Throwable $e) {
            if (! request()->is('api/*') || $e instanceof ValidationException) {
                return;
            }

            $statusCode = null;

            if ($e instanceof ApiException) {
                $statusCode = $e->getStatusCode();
            } elseif ($e instanceof HttpException) {
                $statusCode = $e->getStatusCode();
            } elseif ($e instanceof AuthenticationException) {
                $statusCode = 401;
            }

            $logLevel = $statusCode !== null && $statusCode < 500 ? 'warning' : 'error';

            Log::log($logLevel, 'API Error', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'url' => request()->fullUrl(),
                'method' => request()->method(),
                'user_id' => auth()->id(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'status_code' => $statusCode,
            ]);
        });

        // Custom API exceptions
        $exceptions->renderable(function (ApiException $e, Request $request) {
            return $e->render($request);
        });

        // Handle rate limiting (Too Many Attempts)
        $exceptions->renderable(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'meta' => [
                        'code' => 429,
                        'status' => 'error',
                        'message' => 'Too many requests. Please slow down.',
                    ],
                    'data' => null,
                    'errors' => null,
                ], 429);
            }
        });

        // Handle Eloquent Model Not Found
        $exceptions->renderable(function (ModelNotFoundException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'meta' => [
                        'code' => 404,
                        'status' => 'error',
                        'message' => 'Resource tidak ditemukan',
                    ],
                    'data' => null,
                    'errors' => null,
                ], 404);
            }
        });

        // Handle HTTP exceptions (404, 403, etc from abort()) - API only
        $exceptions->renderable(function (HttpException $e, Request $request) {
            // Only handle for API requests
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null; // Let Laravel handle web requests
            }

            $statusCode = $e->getStatusCode();
            $message = $e->getMessage() ?: match ($statusCode) {
                401 => 'Unauthenticated',
                403 => 'Forbidden',
                404 => 'Not found',
                405 => 'Method not allowed',
                429 => 'Too many requests',
                500 => 'Server error',
                503 => 'Service unavailable',
                default => 'Error occurred',
            };

            return response()->json([
                'meta' => [
                    'code' => $statusCode,
                    'status' => 'error',
                    'message' => $message,
                ],
                'data' => null,
                'errors' => null,
            ], $statusCode);
        });

        // Handle RuntimeException (file upload, etc) - API only
        $exceptions->renderable(function (RuntimeException $e, Request $request) {
            // Only handle for API requests
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null; // Let Laravel handle web requests with debug page
            }

            return response()->json([
                'meta' => [
                    'code' => 422,
                    'status' => 'error',
                    'message' => $e->getMessage(),
                ],
                'data' => null,
                'errors' => null,
            ], 422);
        });

        // Handle validation exceptions for API
        $exceptions->renderable(function (ValidationException $e, Request $request) {
            // Helpdesk reads "message" and "errors" at the top, by its integration contract.
            if ($request->is('api/helpdesk/*')) {
                return response()->json(['message' => $e->validator->errors()->first(), 'errors' => $e->errors()], $e->status);
            }

            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'meta' => [
                        'code' => $e->status,
                        'status' => 'error',
                        'message' => 'Validation error',
                    ],
                    'data' => null,
                    'errors' => $e->errors(),
                ], $e->status);
            }
        });

        // Handle authentication exceptions
        $exceptions->renderable(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'meta' => [
                        'code' => 401,
                        'status' => 'error',
                        'message' => 'Unauthenticated. Please login again.',
                    ],
                    'data' => null,
                    'errors' => null,
                ], 401);
            }

            return redirect()->guest(route('filament.admin.auth.login'));
        });

        // Don't report these exceptions
        $exceptions->dontReport([
            // Add exceptions you don't want reported
        ]);

        // Don't flash these inputs
        $exceptions->dontFlash([
            'current_password',
            'password',
            'password_confirmation',
        ]);
    })
    ->create();
