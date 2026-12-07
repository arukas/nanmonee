<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property int $admin_mcp_token_id
 * @property int $actor_id
 * @property string $tool
 * @property string|null $target_id
 * @property string $result_code
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpCall newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpCall newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpCall query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpCall whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpCall whereAdminMcpTokenId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpCall whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpCall whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpCall whereResultCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpCall whereTargetId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpCall whereTool($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AdminMcpCall whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class AdminMcpCall extends Model
{
    use HasUuids;

    public static function record(AdminMcpToken $token, string $tool, string $code, ?string $target = null): self
    {
        return self::forceCreate([
            'admin_mcp_token_id' => $token->id,
            'actor_id' => $token->user_id,
            'tool' => $tool,
            'target_id' => $target,
            'result_code' => $code,
        ]);
    }
}
