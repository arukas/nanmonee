<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $node_id
 * @property int $user_id
 * @property string $usage_date
 * @property int $upload_bytes
 * @property int $download_bytes
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TrafficDailyUsage newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TrafficDailyUsage newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TrafficDailyUsage query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TrafficDailyUsage whereDownloadBytes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TrafficDailyUsage whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TrafficDailyUsage whereNodeId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TrafficDailyUsage whereUploadBytes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TrafficDailyUsage whereUsageDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TrafficDailyUsage whereUserId($value)
 * @mixin \Eloquent
 */
#[Fillable(['node_id', 'user_id', 'usage_date', 'upload_bytes', 'download_bytes'])]
class TrafficDailyUsage extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['usage_date' => 'string', 'upload_bytes' => 'integer', 'download_bytes' => 'integer'];
    }
}
