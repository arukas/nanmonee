<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $announcement_id
 * @property int $actor_id
 * @property string $action
 * @property array<array-key, mixed>|null $values_before
 * @property array<array-key, mixed> $values_after
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\User $actor
 * @property-read \App\Models\Announcement $announcement
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AnnouncementOperation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AnnouncementOperation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AnnouncementOperation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AnnouncementOperation whereAction($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AnnouncementOperation whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AnnouncementOperation whereAnnouncementId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AnnouncementOperation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AnnouncementOperation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AnnouncementOperation whereValuesAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AnnouncementOperation whereValuesBefore($value)
 * @mixin \Eloquent
 */
#[Fillable(['announcement_id', 'actor_id', 'action', 'values_before', 'values_after'])]
class AnnouncementOperation extends Model
{
    public const ?string UPDATED_AT = null;

    protected function casts(): array
    {
        return ['values_before' => 'array', 'values_after' => 'array'];
    }

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
