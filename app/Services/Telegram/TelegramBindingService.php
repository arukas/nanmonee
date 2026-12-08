<?php

namespace App\Services\Telegram;

use App\Models\TelegramBinding;
use App\Models\TelegramBindingTicket;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TelegramBindingService
{
    public const int TICKET_TTL_MINUTES = 10;

    public const PREFERENCE_RULES = [
        'daily' => ['sometimes', 'boolean'],
        'announcement' => ['sometimes', 'boolean'],
    ];

    public const string SCAN_SCANNED = 'scanned';

    public const string SCAN_ALREADY_BOUND = 'already_bound';

    public const string SCAN_CHAT_TAKEN = 'chat_taken';

    public const string SCAN_INVALID = 'invalid';

    public const string SCAN_EXPIRED = 'expired';

    public const string CONFIRM_BOUND = 'bound';

    public const string CONFIRM_NOT_READY = 'not_ready';

    public const string CONFIRM_EXPIRED = 'expired';

    public const string CONFIRM_INVALID = 'invalid';

    public const string CONFIRM_CHAT_TAKEN = 'chat_taken';

    public const string CONFIRM_CONFLICT = 'conflict';

    public function isReady(TelegramSetting $settings): bool
    {
        return $settings->hasToken()
            && $settings->bot_username !== null
            && (bool) config('telegram.enabled')
            && $settings->is_enabled;
    }

    /**
     * Create a 10-minute one-time ticket. Only the hash is stored; the raw
     * token is returned once for the deep link and never persisted.
     *
     * @return array{ticket: TelegramBindingTicket, token: string}
     */
    public function createTicket(User $user): array
    {
        $token = Str::random(48);

        $ticket = DB::transaction(function () use ($user, $token): TelegramBindingTicket {
            TelegramBindingTicket::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->delete();

            return TelegramBindingTicket::query()->create([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addMinutes(self::TICKET_TTL_MINUTES),
            ]);
        });

        return ['ticket' => $ticket, 'token' => $token];
    }

    /**
     * Record the private chat that sent /start <token>. The binding is still
     * pending until the logged-in member confirms it on the website.
     *
     * @return array{code: string, ticket: TelegramBindingTicket|null}
     */
    public function scan(string $token, int $telegramUserId, int $chatId): array
    {
        $ticket = TelegramBindingTicket::query()
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if (! $ticket || $ticket->used_at !== null) {
            return ['code' => self::SCAN_INVALID, 'ticket' => null];
        }

        if ($ticket->isExpired()) {
            return ['code' => self::SCAN_EXPIRED, 'ticket' => null];
        }

        $chatBinding = TelegramBinding::query()->where('chat_id', $chatId)->first();
        $userBinding = TelegramBinding::query()->where('telegram_user_id', $telegramUserId)->first();

        foreach ([$chatBinding, $userBinding] as $binding) {
            if ($binding !== null && $binding->user_id !== $ticket->user_id) {
                return ['code' => self::SCAN_CHAT_TAKEN, 'ticket' => null];
            }
        }

        if ($chatBinding !== null) {
            $ticket->forceFill([
                'telegram_user_id' => $telegramUserId,
                'chat_id' => $chatId,
                'scanned_at' => now(),
                'used_at' => now(),
            ])->save();

            return ['code' => self::SCAN_ALREADY_BOUND, 'ticket' => $ticket];
        }

        $ticket->forceFill([
            'telegram_user_id' => $telegramUserId,
            'chat_id' => $chatId,
            'scanned_at' => now(),
        ])->save();

        return ['code' => self::SCAN_SCANNED, 'ticket' => $ticket];
    }

    /**
     * Complete the binding after the member confirms on the website. Rebinding
     * replaces the member's previous chat and cancels its pending deliveries.
     *
     * @return array{code: string, binding: TelegramBinding|null}
     */
    public function confirm(User $user, int $ticketId): array
    {
        $ticket = TelegramBindingTicket::query()
            ->whereKey($ticketId)
            ->where('user_id', $user->id)
            ->first();

        if (! $ticket || $ticket->used_at !== null) {
            return ['code' => self::CONFIRM_INVALID, 'binding' => null];
        }

        if ($ticket->isExpired()) {
            return ['code' => self::CONFIRM_EXPIRED, 'binding' => null];
        }

        if (! $ticket->isScanned() || $ticket->chat_id === null || $ticket->telegram_user_id === null) {
            return ['code' => self::CONFIRM_NOT_READY, 'binding' => null];
        }

        try {
            return DB::transaction(function () use ($user, $ticketId): array {
                $ticket = TelegramBindingTicket::query()->whereKey($ticketId)->lockForUpdate()->first();
                if (! $ticket || $ticket->used_at !== null || $ticket->isExpired() || ! $ticket->isScanned()) {
                    return ['code' => self::CONFIRM_INVALID, 'binding' => null];
                }

                $existingForChat = TelegramBinding::query()
                    ->where('chat_id', $ticket->chat_id)
                    ->lockForUpdate()
                    ->first();

                if ($existingForChat !== null && $existingForChat->user_id !== $user->id) {
                    return ['code' => self::CONFIRM_CHAT_TAKEN, 'binding' => null];
                }

                $existingForUser = TelegramBinding::query()
                    ->where('user_id', $user->id)
                    ->lockForUpdate()
                    ->first();

                if ($existingForUser !== null
                    && $existingForUser->chat_id === $ticket->chat_id
                    && $existingForUser->telegram_user_id === $ticket->telegram_user_id) {
                    $ticket->forceFill(['used_at' => now()])->save();

                    return ['code' => self::CONFIRM_BOUND, 'binding' => $existingForUser];
                }

                $nextVersion = 1;
                if ($existingForUser !== null) {
                    $nextVersion = $existingForUser->version + 1;
                    $this->cancelPending($existingForUser->id);
                    $existingForUser->delete();
                }

                $binding = TelegramBinding::query()->create([
                    'user_id' => $user->id,
                    'telegram_user_id' => $ticket->telegram_user_id,
                    'chat_id' => $ticket->chat_id,
                    'daily_enabled' => $existingForUser?->daily_enabled ?? true,
                    'announcement_enabled' => $existingForUser?->announcement_enabled ?? true,
                    'quota_alerts_enabled' => $existingForUser?->quota_alerts_enabled ?? false,
                    'expiry_reminders_enabled' => $existingForUser?->expiry_reminders_enabled ?? false,
                    'version' => $nextVersion,
                ]);

                $ticket->forceFill(['used_at' => now()])->save();

                TelegramBindingTicket::query()
                    ->where('user_id', $user->id)
                    ->whereKeyNot($ticket->id)
                    ->whereNull('used_at')
                    ->delete();

                return ['code' => self::CONFIRM_BOUND, 'binding' => $binding];
            });
        } catch (QueryException) {
            // A concurrent confirmation took the same chat or telemetry id.
            return ['code' => self::CONFIRM_CONFLICT, 'binding' => null];
        }
    }

    public function unbind(User $user): bool
    {
        $binding = TelegramBinding::query()->where('user_id', $user->id)->first();
        if ($binding === null) {
            return false;
        }

        DB::transaction(function () use ($binding): void {
            $this->cancelPending($binding->id);
            $binding->delete();
        });

        return true;
    }

    public function unsubscribeAll(TelegramBinding $binding): void
    {
        DB::transaction(function () use ($binding): void {
            $current = TelegramBinding::query()->lockForUpdate()->find($binding->id);
            if ($current === null) {
                return;
            }

            $columns = array_column(TelegramBinding::NOTIFICATION_PREFERENCES, 'column');
            $current->fill(array_fill_keys($columns, false));
            if ($current->isDirty()) {
                $current->version++;
                $current->save();
            }

            $this->cancelPending($current->id);
        }, 5);
    }

    public function updatePreferences(
        User $user,
        bool $daily,
        bool $announcement,
        ?bool $quotaAlerts = null,
        ?bool $expiryReminders = null,
    ): ?TelegramBinding {
        return DB::transaction(function () use ($user, $daily, $announcement, $quotaAlerts, $expiryReminders): ?TelegramBinding {
            $binding = TelegramBinding::query()->where('user_id', $user->id)->lockForUpdate()->first();

            return $binding ? $this->savePreferences($binding, [
                TelegramDelivery::KIND_DAILY => $daily,
                TelegramDelivery::KIND_ANNOUNCEMENT => $announcement,
                TelegramDelivery::KIND_QUOTA_ALERT => $quotaAlerts,
                TelegramDelivery::KIND_EXPIRY_REMINDER => $expiryReminders,
            ]) : null;
        }, 5);
    }

    /** @param array<string, bool|null> $values */
    private function savePreferences(TelegramBinding $binding, array $values): TelegramBinding
    {
        foreach ($values as $kind => $enabled) {
            if ($enabled !== null) {
                $binding->setAttribute(TelegramBinding::NOTIFICATION_PREFERENCES[$kind]['column'], $enabled);
            }
        }
        if (! $binding->isDirty()) {
            return $binding;
        }

        if ($binding->isDirty(['daily_enabled', 'announcement_enabled'])) {
            $binding->version++;
        }
        $binding->save();

        foreach ($values as $kind => $enabled) {
            if ($enabled === false && $binding->wasChanged(TelegramBinding::NOTIFICATION_PREFERENCES[$kind]['column'])) {
                $this->cancelKind($binding->id, $kind);
            }
        }

        return $binding;
    }

    public function setPreference(TelegramBinding $binding, string $kind, bool $enabled): ?TelegramBinding
    {
        if (! isset(TelegramBinding::NOTIFICATION_PREFERENCES[$kind])) {
            return null;
        }

        return DB::transaction(function () use ($binding, $kind, $enabled): ?TelegramBinding {
            $current = TelegramBinding::query()->whereRelation('user', 'is_active', true)
                ->lockForUpdate()->find($binding->id);

            return $current ? $this->savePreferences($current, [$kind => $enabled]) : null;
        }, 5);
    }

    public function bindingForChat(int $chatId, int $telegramUserId): ?TelegramBinding
    {
        return TelegramBinding::query()->with('user')
            ->where('chat_id', $chatId)->where('telegram_user_id', $telegramUserId)->first();
    }

    public function bindingForUser(User $user): ?TelegramBinding
    {
        return TelegramBinding::query()->where('user_id', $user->id)->first();
    }

    public function cancelOpenTickets(User $user): int
    {
        return TelegramBindingTicket::query()
            ->where('user_id', $user->id)
            ->whereNull('used_at')
            ->delete();
    }

    public function pruneTickets(): int
    {
        return TelegramBindingTicket::query()
            ->where('expires_at', '<=', now()->subDay())
            ->orWhere(fn ($query) => $query->whereNotNull('used_at')->where('used_at', '<=', now()->subDay()))
            ->delete();
    }

    private function cancelPending(int $bindingId): void
    {
        TelegramDelivery::query()
            ->where('binding_id', $bindingId)
            ->where('status', TelegramDelivery::STATUS_PENDING)
            ->update([
                'status' => TelegramDelivery::STATUS_CANCELLED,
                'error_code' => 'unbound',
                'updated_at' => now(),
            ]);
    }

    private function cancelKind(int $bindingId, string $kind): void
    {
        TelegramDelivery::query()
            ->where('binding_id', $bindingId)
            ->where('kind', $kind)
            ->where('status', TelegramDelivery::STATUS_PENDING)
            ->update([
                'status' => TelegramDelivery::STATUS_CANCELLED,
                'error_code' => 'unsubscribed',
                'updated_at' => now(),
            ]);
    }
}
