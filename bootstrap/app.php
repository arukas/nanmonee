<?php

use App\Http\Controllers\MihomoRuleSetController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\LogSubscriptionRequest;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::get('s/{token}', [SubscriptionController::class, 'legacy'])->where('token', SubscriptionController::TOKEN_PATTERN)
                ->middleware(['api', 'throttle:subscriptions'])->name('subscriptions.legacy.path');
            Route::get('rules/{name}.mrs', MihomoRuleSetController::class)->whereIn('name', ['cn-domain', 'cn-ip'])
                ->middleware('throttle:mihomo-rules')->name('rules.mihomo');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trimStrings(except: ['hysteria2_obfs_password', 'params.arguments.hysteria2_obfs_password']);
        $middleware->append(LogSubscriptionRequest::class);
        $middleware->web(append: [EnsureAccountIsActive::class]);
        $middleware->redirectUsersTo(fn () => route('home'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['age_public_key', 'hysteria2_obfs_password', 'reality_private_key', 'reality_short_id', 'connection_uuid', 'subscription_token', 'subscription_token_hash', 'api_key', 'api_key_hash', 'token', 'certificate_pem', 'private_key_pem', 'cloudflare_token', 'acme_account_key']);
        $exceptions->report(function (Throwable $exception) {
            if (! app()->bound('request')) {
                return;
            }

            if (request()->is('mcp/admin')) {
                Log::error('Admin MCP request failed', ['exception_type' => $exception::class]);

                return false;
            }

            if (request()->is('api/*', 's/*') && ! request()->is('api/telegram/*')) {
                Log::error('Node API request failed', ['exception_type' => $exception::class]);

                return false;
            }
        });
        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($request->is('api/*', 's/*', 'mcp/admin')) {
                $status = $exception instanceof ValidationException ? 422 : ($exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500);

                return response()->json(
                    ['message' => Response::$statusTexts[$status] ?? 'Request failed'],
                    $status,
                    $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : []
                )
                    ->header('Cache-Control', 'no-store, private')
                    ->header('Referrer-Policy', 'no-referrer')->header('X-Content-Type-Options', 'nosniff');
            }
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 's/*', 'mcp/admin') || $request->expectsJson(),
        );
    })->create();
