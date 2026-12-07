<?php

namespace App\Http\Controllers;

use App\Models\TelegramSetting;
use App\Services\Telegram\TelegramWebhookHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramWebhookHandler $handler): JsonResponse
    {
        $settings = TelegramSetting::current();
        $secret = $settings->webhook_secret;
        $provided = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        abort_if(! is_string($secret) || $secret === '' || ! hash_equals($secret, $provided), 403, 'Forbidden');
        abort_if($settings->bot_id === null, 403, 'Forbidden');

        $raw = $request->getContent();
        abort_if(strlen($raw) > (int) config('telegram.max_webhook_bytes'), 413, 'Payload Too Large');

        $update = json_decode($raw, true);
        abort_unless(is_array($update) && is_int($update['update_id'] ?? null), 400, 'Bad Request');

        $kind = match (true) {
            is_array($update['message'] ?? null) => 'message',
            is_array($update['my_chat_member'] ?? null) => 'my_chat_member',
            default => 'other',
        };
        $process = (bool) config('telegram.enabled') && $settings->is_enabled;

        DB::transaction(function () use ($update, $settings, $handler, $kind, $process): void {
            $inserted = DB::table('telegram_updates')->insertOrIgnore([
                'bot_id' => $settings->bot_id,
                'update_id' => $update['update_id'],
                'kind' => $kind,
                'created_at' => now(),
            ]);

            if ($inserted === 1 && $process) {
                $handler->handle($update, $settings);
            }
        });

        return response()->json(['ok' => true], 200, [
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
