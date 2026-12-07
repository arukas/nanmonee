<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $certificate_id
 * @property int $actor_id
 * @property string $action
 * @property array<array-key, mixed>|null $values_before
 * @property array<array-key, mixed> $values_after
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\User $actor
 * @property-read \App\Models\Certificate|null $certificate
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CertificateOperation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CertificateOperation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CertificateOperation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CertificateOperation whereAction($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CertificateOperation whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CertificateOperation whereCertificateId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CertificateOperation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CertificateOperation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CertificateOperation whereValuesAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CertificateOperation whereValuesBefore($value)
 * @mixin \Eloquent
 */
#[Fillable(['certificate_id', 'actor_id', 'action', 'values_before', 'values_after'])]
class CertificateOperation extends Model
{
    public const ?string UPDATED_AT = null;

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    protected function casts(): array
    {
        return ['values_before' => 'array', 'values_after' => 'array'];
    }
}
