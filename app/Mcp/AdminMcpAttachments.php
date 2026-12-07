<?php

namespace App\Mcp;

use App\Http\Middleware\AuthenticateAdminMcp;
use App\Models\AdminMcpCall;
use App\Models\AdminMcpToken;
use App\Models\TelegramBindingTicket;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class AdminMcpAttachments
{
    public const URI_PREFIX = 'nanmonee://admin/attachments/';

    public static function token(): ?AdminMcpToken
    {
        return request()->attributes->get(AuthenticateAdminMcp::TOKEN_ATTRIBUTE);
    }

    public function issue(
        string $callId,
        string $filename,
        string $mimeType,
        string $contents,
        ?Model $target = null,
        array $scopes = [],
    ): array {
        $token = self::token();
        $scopes = [AdminMcpToken::SENSITIVE, ...$scopes];
        abort_unless($token?->permits($scopes) && request()->isSecure(), 403);
        $id = (string) Str::uuid();
        $expires = $target instanceof TelegramBindingTicket ? $target->expires_at : now()->addMinutes(5);
        $metadata = [
            'uri' => self::URI_PREFIX.$id,
            'filename' => $filename,
            'mime_type' => $mimeType,
            'expires_at' => $expires->toIso8601String(),
        ];
        $encrypted = Crypt::encryptString(json_encode([
            'token_id' => $token->id,
            'call_id' => $callId,
            'target_type' => $target === null ? null : $target::class,
            'target_id' => $target?->getKey(),
            'scopes' => $scopes,
            'contents' => $contents,
            ...$metadata,
        ], JSON_THROW_ON_ERROR));
        abort_unless(Cache::put('admin-mcp:attachment:'.$id, $encrypted, $expires), 503);

        return $metadata;
    }

    public function read(string $uri): array
    {
        $token = self::token();
        abort_unless($token?->permits([AdminMcpToken::SENSITIVE]) && request()->isSecure(), 403);
        $id = Str::after($uri, self::URI_PREFIX);
        abort_unless($uri === self::URI_PREFIX.$id && Str::isUuid($id), 404);
        $encrypted = Cache::get('admin-mcp:attachment:'.$id);
        abort_unless(is_string($encrypted), 404);

        try {
            $attachment = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException) {
            abort(404);
        }

        abort_unless(
            $attachment['token_id'] === $token->id
                && $token->permits($attachment['scopes'])
                && now()->lt($attachment['expires_at'])
                && AdminMcpCall::query()->whereKey($attachment['call_id'])
                    ->where('admin_mcp_token_id', $token->id)->where('result_code', 'ok')->exists(),
            404,
        );

        $target = $attachment['target_type'];
        if ($target === TelegramBindingTicket::class) {
            abort_unless(TelegramBindingTicket::query()->whereKey($attachment['target_id'])
                ->where('user_id', $token->user_id)->whereNull('used_at')->whereNull('scanned_at')
                ->where('expires_at', '>', now())->exists(), 404);
        } elseif ($target !== null) {
            Gate::authorize('update', $target::findOrFail($attachment['target_id']));
        }

        return array_intersect_key($attachment, array_flip(['uri', 'filename', 'mime_type', 'expires_at', 'contents']));
    }
}
