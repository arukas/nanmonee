<?php

namespace App\Services\Telegram;

use App\Jobs\SendTelegramMessage;
use App\Models\TelegramBinding;
use App\Models\TelegramChat;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Services\NodeAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class TelegramDeliveryService
{
    /**
     * Create a one-off reply for an inbound update. The update ID makes the
     * record idempotent if Telegram retries the same webhook delivery.
     */
    public function queueReply(int $updateId, int $chatId, string $text, ?array $replyMarkup = null, ?TelegramBinding $binding = null, ?int $subscriptionPage = null): ?TelegramDelivery
    {
        $settings = TelegramSetting::current();
        if (! $settings->bot_id || ! $settings->hasToken()) {
            return null;
        }

        $delivery = TelegramDelivery::query()->create([
            'bot_id' => $settings->bot_id,
            'kind' => TelegramDelivery::KIND_REPLY,
            'dedupe_key' => 'reply:'.$settings->bot_id.':'.$updateId,
            'chat_id' => $chatId,
            'binding_id' => $binding?->id,
            'setting_version' => $settings->version,
            'text' => $text,
            'reply_markup' => $replyMarkup,
            'subscription_page' => $subscriptionPage,
            'status' => TelegramDelivery::STATUS_PENDING,
        ]);

        $this->enqueue($delivery);

        return $delivery;
    }

    public function queuePrivatePush(
        TelegramSetting $settings,
        TelegramBinding $binding,
        string $kind,
        string $key,
        string $text,
    ): TelegramDelivery {
        $delivery = TelegramDelivery::query()->firstOrCreate(['dedupe_key' => $key], [
            'bot_id' => $settings->bot_id,
            'kind' => $kind,
            'chat_id' => $binding->chat_id,
            'binding_id' => $binding->id,
            'setting_version' => $settings->version,
            'text' => $text,
            'status' => TelegramDelivery::STATUS_PENDING,
        ]);
        if ($delivery->wasRecentlyCreated) {
            $this->enqueue($delivery);
        }

        return $delivery;
    }

    /**
     * Queue a record that was already created inside the caller's transaction.
     */
    public function enqueue(TelegramDelivery $delivery): void
    {
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->dispatch($delivery->id));

            return;
        }

        $this->dispatch($delivery->id);
    }

    /**
     * Attempt exactly one delivery. Returns one of sent, failed, cancelled,
     * unknown, retry or skip; "retry" carries a delay in seconds.
     */
    public function send(int $deliveryId): array
    {
        $delivery = TelegramDelivery::query()->find($deliveryId);
        if (! $delivery || ! $delivery->isPending()) {
            return $this->outcome('skip');
        }

        $now = now();
        $claimed = TelegramDelivery::query()
            ->whereKey($deliveryId)
            ->where('status', TelegramDelivery::STATUS_PENDING)
            ->update([
                'status' => TelegramDelivery::STATUS_SENDING,
                'attempts' => DB::raw('attempts + 1'),
                'queued_at' => null,
                'last_attempt_at' => $now,
                'updated_at' => $now,
            ]);

        if ($claimed === 0) {
            return $this->outcome('skip');
        }

        $delivery->refresh();
        $settings = TelegramSetting::current();

        if (! config('telegram.enabled')) {
            return $this->cancel($delivery, 'service_disabled');
        }

        if (! $settings->hasToken()
            || $delivery->bot_id !== $settings->bot_id
            || $delivery->setting_version !== $settings->version) {
            return $this->cancel($delivery, 'configuration_changed');
        }

        if (! $settings->is_enabled) {
            return $this->cancel($delivery, 'site_disabled');
        }

        $audienceCode = $this->audienceCancellation($delivery);
        if ($audienceCode !== null) {
            return $this->cancel($delivery, $audienceCode);
        }

        $throttleDelay = $this->throttleDelay($delivery);
        if ($throttleDelay !== null) {
            return $this->retry($delivery, $throttleDelay);
        }

        $text = $delivery->subscription_page === null ? $delivery->text : $this->subscriptionNodes($delivery);
        $result = (new TelegramApi($settings->token))->sendMessage($delivery->chat_id, $text, $delivery->reply_markup);

        if ($result->ok) {
            $delivery->forceFill([
                'status' => TelegramDelivery::STATUS_SENT,
                'sent_at' => now(),
                'telegram_message_id' => (int) ($result->result['message_id'] ?? 0) ?: null,
                'error_code' => null,
            ])->save();

            return $this->outcome('sent');
        }

        if ($result->isTransportFailure()) {
            $delivery->forceFill([
                'status' => TelegramDelivery::STATUS_UNKNOWN,
                'error_code' => 'unknown_result',
            ])->save();

            return $this->outcome('unknown');
        }

        if ($result->isTokenFailure()) {
            $this->blockSending($delivery);
            $delivery->forceFill([
                'status' => TelegramDelivery::STATUS_FAILED,
                'error_code' => 'token_invalid',
            ])->save();

            return $this->outcome('failed');
        }

        if ($result->isRateLimited()) {
            return $this->retry($delivery, max(1, $result->retryAfter ?? (int) config('telegram.retry_after_fallback')));
        }

        if ($result->errorCode === null || $result->errorCode >= 500) {
            if ($delivery->attempts >= (int) config('telegram.max_attempts')) {
                $delivery->forceFill([
                    'status' => TelegramDelivery::STATUS_FAILED,
                    'error_code' => 'telegram_unavailable',
                ])->save();

                return $this->outcome('failed');
            }

            return $this->retry($delivery, $this->backoff($delivery->attempts));
        }

        $this->permanentFailure($delivery, (int) $result->errorCode);

        $delivery->forceFill([
            'status' => TelegramDelivery::STATUS_FAILED,
            'error_code' => $this->safeErrorCode((int) $result->errorCode),
        ])->save();

        return $this->outcome('failed');
    }

    /**
     * Recover pending records whose initial queue push was lost, and mark
     * deliveries interrupted mid-request as unknown instead of resending them.
     */
    public function scan(): array
    {
        $unknown = TelegramDelivery::query()
            ->where('status', TelegramDelivery::STATUS_SENDING)
            ->where('updated_at', '<=', now()->subSeconds(120))
            ->update(['status' => TelegramDelivery::STATUS_UNKNOWN, 'error_code' => 'worker_interrupted', 'updated_at' => now()]);

        $queued = 0;
        TelegramDelivery::query()
            ->where('status', TelegramDelivery::STATUS_PENDING)
            ->where('updated_at', '<=', now()->subSeconds(60))
            ->where(fn ($query) => $query->whereNull('queued_at')->orWhere('queued_at', '<=', now()->subMinutes(10)))
            ->orderBy('id')
            ->limit(500)
            ->pluck('id')
            ->each(function (int $id) use (&$queued): void {
                $queued += (int) $this->dispatch($id);
            });

        return ['unknown' => $unknown, 'queued' => $queued];
    }

    /**
     * Hook extended by later Telegram features. Returning a code cancels the
     * delivery before any HTTP request is made.
     */
    protected function audienceCancellation(TelegramDelivery $delivery): ?string
    {
        return match ($delivery->kind) {
            TelegramDelivery::KIND_REPLY => $delivery->binding_id === null
                ? null
                : $this->bindingCancellation($delivery, $delivery->kind),
            TelegramDelivery::KIND_DAILY, TelegramDelivery::KIND_QUOTA_ALERT, TelegramDelivery::KIND_EXPIRY_REMINDER, TelegramDelivery::KIND_TEST => $this->bindingCancellation($delivery, $delivery->kind),
            TelegramDelivery::KIND_ANNOUNCEMENT => $delivery->binding_id === null
                ? $this->announcementCancellation($delivery)
                : $this->bindingCancellation($delivery, TelegramDelivery::KIND_ANNOUNCEMENT),
            default => 'unsupported_kind',
        };
    }

    /**
     * A private push must match the original binding and chat, plus the
     * version when supplied. Quota alerts also need a current quota event.
     */
    private function bindingCancellation(TelegramDelivery $delivery, string $kind): ?string
    {
        if ($delivery->binding_id === null) {
            return 'unbound';
        }

        $binding = TelegramBinding::query()->with('user')->find($delivery->binding_id);
        if ($binding === null) {
            return 'unbound';
        }

        if ($delivery->chat_id !== $binding->chat_id) {
            return 'chat_mismatch';
        }

        if ($delivery->binding_version !== null && $delivery->binding_version !== $binding->version) {
            return 'binding_changed';
        }

        if ($binding->user === null || ! $binding->user->is_active) {
            return 'member_inactive';
        }

        if (in_array($kind, [TelegramDelivery::KIND_REPLY, TelegramDelivery::KIND_TEST], true)) {
            return null;
        }

        if (! $binding->allows($kind)) {
            return 'unsubscribed';
        }

        if ($kind === TelegramDelivery::KIND_QUOTA_ALERT
            && (app(TelegramUsageService::class)->quotaAlert($binding->user)['key'] ?? null) !== $delivery->dedupe_key) {
            return 'quota_changed';
        }

        if ($kind === TelegramDelivery::KIND_EXPIRY_REMINDER
            && (app(TelegramUsageService::class)->expiryReminder($binding->user)['key'] ?? null) !== $delivery->dedupe_key) {
            return 'expiry_changed';
        }

        return null;
    }

    /**
     * A group/channel announcement is only valid for the currently selected
     * target and while the Bot still has posting rights. This also prevents an
     * old task from being retargeted after the administrator changes chats.
     */
    private function announcementCancellation(TelegramDelivery $delivery): ?string
    {
        $settings = TelegramSetting::current();

        if ($delivery->chat_id !== $settings->announcement_chat_id) {
            return 'target_changed';
        }

        $chat = TelegramChat::query()->where('chat_id', $delivery->chat_id)->first();
        if ($chat === null || ! $chat->isUsable()) {
            return 'target_unavailable';
        }

        return null;
    }

    /**
     * A permanent 400/403 means the selected group/channel can no longer be
     * posted to; disable it so later announcements are not attempted.
     */
    protected function permanentFailure(TelegramDelivery $delivery, int $errorCode): void
    {
        if ($delivery->kind !== TelegramDelivery::KIND_ANNOUNCEMENT || $delivery->binding_id !== null) {
            return;
        }

        $chat = TelegramChat::query()->where('chat_id', $delivery->chat_id)->first();
        if ($chat !== null) {
            app(TelegramChatService::class)->disableSelected($chat, 'target_blocked');
        }
    }

    private function dispatch(int $deliveryId): bool
    {
        $queuedAt = now();
        $claimed = TelegramDelivery::query()
            ->whereKey($deliveryId)
            ->where('status', TelegramDelivery::STATUS_PENDING)
            ->where(fn ($query) => $query->whereNull('queued_at')->orWhere('queued_at', '<=', now()->subMinutes(10)))
            ->update(['queued_at' => $queuedAt]);
        if ($claimed === 0) {
            return false;
        }

        try {
            SendTelegramMessage::dispatch($deliveryId)->onQueue((string) config('telegram.queue'));
        } catch (Throwable) {
            // The per-minute scanner retries pending records whose queue push
            // failed; never log the payload.
            TelegramDelivery::query()->whereKey($deliveryId)->where('status', TelegramDelivery::STATUS_PENDING)
                ->where('queued_at', $queuedAt)->update(['queued_at' => null]);

            return false;
        }

        return true;
    }

    private function subscriptionNodes(TelegramDelivery $delivery): string
    {
        // Resolve entitlement at send time: retries may outlive a plan or a node assignment.
        $member = TelegramBinding::query()->whereKey($delivery->binding_id)->where('chat_id', $delivery->chat_id)
            ->first()?->user;
        if (! $member?->credential) {
            return '当前没有可用的订阅节点。';
        }

        $nodes = app(NodeAccess::class)->nodesQuery($member->credential)
            ->simplePaginate(8, page: $delivery->subscription_page);
        if ($nodes->isEmpty()) {
            return $delivery->subscription_page === 1 ? '当前没有可用的订阅节点。' : '本页没有节点，发送 /subscription 返回第一页。';
        }

        $lines = ['我的订阅节点 · 第 '.$delivery->subscription_page.' 页'];
        foreach ($nodes as $node) {
            $lines[] = '';
            $lines[] = $node->name.' · '.$node->protocol->label().' · '.$node->traffic_multiplier.' 倍';
            if ($specs = $node->vps->networkSpecs()) {
                $lines[] = '所属 VPS：'.implode(' · ', $specs);
            }
        }
        if ($nodes->hasMorePages()) {
            $lines[] = "\n下一页：/subscription ".($delivery->subscription_page + 1);
        }

        return implode("\n", $lines);
    }

    private function throttleDelay(TelegramDelivery $delivery): ?int
    {
        $chatKey = 'telegram:chat:'.$delivery->chat_id;
        if (! Cache::add($chatKey, 1, 1)) {
            return 1;
        }

        $botKey = 'telegram:bot:'.$delivery->bot_id;
        $count = (int) Cache::get($botKey, 0);
        if ($count >= 25) {
            Cache::forget($chatKey);

            return 1;
        }

        Cache::put($botKey, $count + 1, 1);

        return null;
    }

    private function retry(TelegramDelivery $delivery, int $delay): array
    {
        $delivery->forceFill([
            'status' => TelegramDelivery::STATUS_PENDING,
            'queued_at' => now(),
            'error_code' => null,
        ])->save();

        return $this->outcome('retry', $delay);
    }

    private function cancel(TelegramDelivery $delivery, string $code): array
    {
        $delivery->forceFill([
            'status' => TelegramDelivery::STATUS_CANCELLED,
            'error_code' => $code,
        ])->save();

        return $this->outcome('cancelled');
    }

    private function blockSending(TelegramDelivery $delivery): void
    {
        DB::transaction(function () use ($delivery): void {
            TelegramSetting::query()->whereKey(1)->update([
                'is_enabled' => false,
                'last_error_code' => 'token_invalid',
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);

            TelegramDelivery::query()
                ->whereKeyNot($delivery->id)
                ->whereIn('status', [TelegramDelivery::STATUS_PENDING, TelegramDelivery::STATUS_SENDING])
                ->update([
                    'status' => TelegramDelivery::STATUS_CANCELLED,
                    'error_code' => 'token_invalid',
                    'updated_at' => now(),
                ]);
        });

        // Keep the current delivery's terminal state consistent with the new
        // settings version, which was bumped inside the transaction above.
        $delivery->refresh();
    }

    private function safeErrorCode(int $errorCode): string
    {
        return match ($errorCode) {
            400 => 'rejected',
            403 => 'blocked',
            default => 'http_'.$errorCode,
        };
    }

    private function backoff(int $attempts): int
    {
        return (int) min(300, 5 * (2 ** max(0, $attempts - 1)));
    }

    private function outcome(string $outcome, int $delay = 0): array
    {
        return ['outcome' => $outcome, 'delay' => $delay];
    }
}
