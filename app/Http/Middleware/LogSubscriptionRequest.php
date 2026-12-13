<?php

namespace App\Http\Middleware;

use App\Subscriptions\AutoSubscription;
use App\Subscriptions\SubscriptionFormat;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LogSubscriptionRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $legacy = $request->is('s', 's/*');
        if (! $legacy && ! $request->is('api/subscriptions', 'api/subscriptions/*', 'subscription/download/*')) {
            return;
        }

        $format = $legacy ? $request->attributes->get('subscription_format') : $this->nativeFormat($request);
        $agent = mb_scrub($request->userAgent() ?? '', 'UTF-8');
        $secrets = '/[0-9a-f]{32,}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/i';
        $agent = preg_replace($secrets, ' ', $agent);
        if (preg_match($secrets, rawurldecode($agent))) {
            $agent = '';
        }
        $agent = preg_replace('/[[:cntrl:]]/u', ' ', $agent);
        $record = [
            'user_id' => $request->attributes->get('subscription_user_id'),
            'is_legacy' => $legacy,
            'format' => $format,
            'ip_address' => filter_var($request->ip(), FILTER_VALIDATE_IP) ?: null,
            'user_agent' => mb_substr($agent, 0, 512, 'UTF-8'),
            'status' => $response->getStatusCode(),
            'requested_at' => now(),
        ];

        try {
            DB::table('subscription_request_logs')->insert($record);
        } catch (Throwable $error) {
            Log::error('Subscription request log write failed', ['exception_type' => $error::class, ...$record]);
        }
    }

    private function nativeFormat(Request $request): ?string
    {
        if ($request->routeIs('subscriptions.auto')) {
            return AutoSubscription::detect($request->userAgent())->logFormat();
        }

        if ($request->is('api/subscriptions/qx/nodes')) {
            return 'qx-nodes';
        }

        if ($request->routeIs('subscriptions.scoped')) {
            return $request->route('channel');
        }

        return $request->segment(4) === null ? SubscriptionFormat::tryFrom($request->segment(3) ?? '')?->value : null;
    }
}
