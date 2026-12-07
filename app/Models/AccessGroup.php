<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroup newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroup newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroup query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroup whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroup whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroup whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroup whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccessGroup whereUpdatedAt($value)
 * @mixin \Eloquent
 */
#[Fillable(['name', 'is_active'])]
class AccessGroup extends Model
{
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
