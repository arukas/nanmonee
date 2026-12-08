<?php

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TelegramApi
{
    public function __construct(private readonly string $token)
    {
    }

    public function getMe(): TelegramResult
    {
        return $this->call('getMe');
    }

    public function getWebhookInfo(): TelegramResult
    {
        return $this->call('getWebhookInfo');
    }

    public function setWebhook(string $url, string $secret): TelegramResult
    {
        return $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'my_chat_member'],
        ]);
    }

    public function deleteWebhook(): TelegramResult
    {
        return $this->call('deleteWebhook', ['drop_pending_updates' => false]);
    }

    public function getChat(string|int $chatId): TelegramResult
    {
        return $this->call('getChat', ['chat_id' => $chatId]);
    }

    public function getChatMember(string|int $chatId, int $userId): TelegramResult
    {
        return $this->call('getChatMember', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    /**
     * Send a plain-text message. Link previews are always disabled and no
     * parse mode is requested, so Telegram never interprets member content.
     */
    public function sendMessage(int|string $chatId, string $text, ?array $replyMarkup = null): TelegramResult
    {
        return $this->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
            'link_preview_options' => ['is_disabled' => true],
            ...($replyMarkup === null ? [] : ['reply_markup' => $replyMarkup]),
        ]);
    }

    public function call(string $method, array $payload = []): TelegramResult
    {
        if (trim($this->token) === '') {
            return TelegramResult::failure('missing_token');
        }

        $url = rtrim((string) config('telegram.api_base'), '/').'/bot'.$this->token.'/'.$method;

        try {
            $response = Http::withOptions(['allow_redirects' => false])
                ->timeout((int) config('telegram.http_timeout'))
                ->connectTimeout((int) config('telegram.http_connect_timeout'))
                ->acceptJson()
                ->asJson()
                ->post($url, $payload);
        } catch (ConnectionException) {
            // The request may already have reached Telegram. Callers must treat
            // this as an unknown outcome and never retry automatically.
            return TelegramResult::failure('connection_failed');
        }

        $body = $response->json();
        if (is_array($body) && ($body['ok'] ?? false) === true) {
            return TelegramResult::success(is_array($body['result'] ?? null) ? $body['result'] : []);
        }

        if ($response->status() === 429) {
            $retryAfter = is_array($body) ? (int) data_get($body, 'parameters.retry_after', 0) : 0;

            return TelegramResult::failure(
                'rate_limited',
                429,
                $retryAfter > 0 ? $retryAfter : null,
                is_array($body) && is_string($body['description'] ?? null) ? $body['description'] : null,
            );
        }

        return TelegramResult::failure(
            'http_'.$response->status(),
            is_array($body) && is_int($body['error_code'] ?? null) ? $body['error_code'] : $response->status(),
            null,
            is_array($body) && is_string($body['description'] ?? null) ? $body['description'] : null,
        );
    }
}
