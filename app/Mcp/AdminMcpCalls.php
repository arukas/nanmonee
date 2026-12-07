<?php

namespace App\Mcp;

use App\Models\AdminMcpCall;
use App\Models\AdminMcpToken;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminMcpCalls
{
    public function write(
        AdminMcpToken $token,
        string $tool,
        ?string $target,
        string $key,
        array $arguments,
        Closure $action,
    ): AdminMcpCall {
        unset($arguments['idempotency_key']);
        $keyHash = hash('sha256', $key);
        $fingerprint = hash_hmac('sha256', json_encode([
            $tool, $target, $this->canonical($arguments),
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), config('app.key'));

        return DB::transaction(function () use ($token, $tool, $target, $keyHash, $fingerprint, $action): AdminMcpCall {
            $id = (string) Str::uuid7();
            $now = now();
            // The insert acquires SQLite's writer lock before any reads in this transaction.
            $inserted = DB::table('admin_mcp_calls')->insertOrIgnore([
                'id' => $id,
                'admin_mcp_token_id' => $token->id,
                'actor_id' => $token->user_id,
                'tool' => $tool,
                'target_id' => $target,
                'result_code' => 'processing',
                'idempotency_key_hash' => $keyHash,
                'request_hash' => $fingerprint,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (! $inserted) {
                $previous = AdminMcpCall::query()->where('admin_mcp_token_id', $token->id)
                    ->where('idempotency_key_hash', $keyHash)->firstOrFail();
                abort_unless(hash_equals($previous->request_hash, $fingerprint), 409);

                return $previous;
            }

            [$code, $result] = $action($id);
            $call = AdminMcpCall::findOrFail($id);
            $call->forceFill(['result_code' => $code, 'result' => $result])->save();

            return $call;
        }, 5);
    }

    private function canonical(array $arguments): array
    {
        if (! array_is_list($arguments)) {
            ksort($arguments, SORT_STRING);
        }

        return array_map(fn ($value) => is_array($value) ? $this->canonical($value) : $value, $arguments);
    }
}
