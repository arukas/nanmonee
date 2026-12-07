<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $bot_id
 * @property int $update_id
 * @property string $kind
 * @property \Illuminate\Support\Carbon $created_at
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramUpdate newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramUpdate newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramUpdate query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramUpdate whereBotId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramUpdate whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramUpdate whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramUpdate whereKind($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramUpdate whereUpdateId($value)
 * @mixin \Eloquent
 */
#[Fillable(['bot_id', 'update_id', 'kind', 'created_at'])]
class TelegramUpdate extends Model
{
    public const ?string UPDATED_AT = null;

    protected function casts(): array
    {
        return ['bot_id' => 'integer', 'update_id' => 'integer', 'created_at' => 'datetime'];
    }
}
