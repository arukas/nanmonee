<?php

namespace App\Subscriptions;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SubscriptionTemplates
{
    public function override(SubscriptionFormat $format, ?int $userId): ?string
    {
        return $this->forFormat($format)->where('user_id', $userId)->value('body');
    }

    public function effective(SubscriptionFormat $format, int $userId): string
    {
        return $this->forFormat($format)
            ->where(fn (Builder $query) => $query->whereNull('user_id')->orWhere('user_id', $userId))
            ->orderByRaw('CASE WHEN user_id IS NULL THEN 1 ELSE 0 END')
            ->value('body') ?? $format->defaultTemplate();
    }

    public function save(SubscriptionFormat $format, ?int $userId, string $body): void
    {
        $key = $userId === null ? '(format) WHERE user_id IS NULL' : '(user_id, format)';
        DB::statement(
            "INSERT INTO subscription_templates (user_id, format, body) VALUES (?, ?, ?) ON CONFLICT {$key} DO UPDATE SET body = excluded.body",
            [$userId, $format->value, $body]
        );
    }

    public function reset(SubscriptionFormat $format, ?int $userId): void
    {
        $this->forFormat($format)->where('user_id', $userId)->delete();
    }

    private function forFormat(SubscriptionFormat $format): Builder
    {
        return DB::table('subscription_templates')->where('format', $format->value);
    }
}
