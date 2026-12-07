<?php

namespace App\Subscriptions;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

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

    public function saveChecked(SubscriptionFormat $format, ?int $userId, mixed $input): void
    {
        $body = Validator::validate(
            ['body' => $input],
            ['body' => ['bail', 'required', 'string', 'max:65536', 'regex:/\A[^\x00]*\z/u']],
            ['body.*' => '请输入最多 65,536 字符的 UTF-8 配置模板。'],
        )['body'];
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        if (substr_count($body, '{{nodes}}') !== 1 || ! $this->hasNodeSlot($format, $body)) {
            throw ValidationException::withMessages(['body' => '请检查配置格式，并在指定位置保留一个节点占位符。']);
        }

        $this->save($format, $userId, rtrim($body, "\n")."\n");
    }

    private function hasNodeSlot(SubscriptionFormat $format, string $body): bool
    {
        if ($format === SubscriptionFormat::Mihomo) {
            return preg_match('/^proxies:[ \t]*\{\{nodes\}\}[ \t]*(?:#.*)?$/m', $body) === 1;
        }

        if ($format === SubscriptionFormat::QuantumultX) {
            return preg_match('/^[ \t]*\[server_local\][ \t]*\n(?:(?![ \t]*\[)[^\n]*\n)*[ \t]*\{\{nodes\}\}[ \t]*$/m', $body) === 1;
        }

        // Two entries expose slots that accept one JSON value but cannot accept a list.
        $parse = fn (string $nodes) => json_decode(strtr($body, [
            '{{nodes}}' => $nodes,
            '{{node_names}}' => '"first test node","second test node"',
        ]));
        $outbounds = $parse('true,true')->outbounds ?? null;
        $comparison = $parse('false,false')->outbounds ?? null;
        if (! is_array($outbounds) || ! is_array($comparison)) {
            return false;
        }

        foreach ($outbounds as $index => $value) {
            if ($value === true && ($outbounds[$index + 1] ?? null) === true
                && $comparison[$index] === false && $comparison[$index + 1] === false) {
                return true;
            }
        }

        return false;
    }
}
