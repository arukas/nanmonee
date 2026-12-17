<?php

namespace App\Providers;

use Closure;
use App\Services\OperationHistory;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Response;
use skoerfgen\ACMECert\ACMECert;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ACMECert::class, fn () => new ACMECert(config('certificates.acme_directory')));
    }

    public function boot(): void
    {
        Event::listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            if (array_key_exists($event->task->description ?? '', OperationHistory::TASKS)) {
                DB::table('scheduled_task_failures')->insert(['task' => $event->task->description, 'created_at' => now()]);
            }
        });

        Auth::viaRequest('admin-mcp', fn () => null);

        Password::defaults(fn () => Password::min(8)->rules([
            function (string $attribute, mixed $value, Closure $fail): void {
                // Bcrypt accepts at most 72 bytes, including multi-byte passwords.
                if (is_string($value) && (strlen($value) > 72 || str_contains($value, "\0"))) {
                    $fail('密码不能包含空字符，且不得超过 72 字节。');
                }
            },
        ]));

        RateLimiter::for('login', function (Request $request): array {
            $username = $request->input('username');

            return [
                Limit::perMinute(20)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('account:'.Str::lower(is_string($username) ? $username : '').'|'.$request->ip()),
            ];
        });

        RateLimiter::for('subscriptions', fn (Request $request) => Limit::perMinute(60)->by('subscription:'.$request->ip()));

        RateLimiter::for('mihomo-rules', fn (Request $request) => Limit::perMinute(120)->by('mihomo-rules:'.$request->ip()));

        RateLimiter::for('node-api-entry', fn (Request $request) => Limit::perMinute(120)->by($request->ip())
            ->after(fn (Response $response) => in_array($response->getStatusCode(), [400, 401, 403], true)));

        RateLimiter::for('node-api', fn (Request $request) => Limit::perMinute(120)->by((string) $request->attributes->get('authenticated_node')->id));

        // The updater polls far less often than a node pushes; its own budget keeps
        // a looping timer from hammering the panel.
        RateLimiter::for('vps-updater-entry', fn (Request $request) => Limit::perMinute(60)->by($request->ip())
            ->response(fn (Request $request, array $headers) => response()
                ->json(['message' => 'Too Many Attempts.'], 429, $headers)
                ->header('Cache-Control', 'no-store, private')));

        RateLimiter::for('vps-updater-api', fn (Request $request) => Limit::perMinute(30)->by('vps-updater:'.(string) $request->attributes->get('authenticated_vps_id')));

        RateLimiter::for('telegram-webhook', fn (Request $request) => Limit::perMinute(240)->by('telegram-webhook:'.$request->ip()));

        RateLimiter::for('telegram-ticket', fn (Request $request) => Limit::perMinute(6)->by('telegram-ticket:'.($request->user()?->getKey() ?? $request->ip())));
    }
}
