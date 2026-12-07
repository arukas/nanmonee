<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $public_address
 * @property string|null $notes
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property array<array-key, mixed>|null $network_snapshot
 * @property array<array-key, mixed>|null $network_measurement
 * @property \Carbon\CarbonImmutable|null $network_measured_at
 * @property string|null $network_probe_token_hash
 * @property int|null $node_release_id
 * @property string|null $upgrade_request_id
 * @property \Carbon\CarbonImmutable|null $upgrade_requested_at
 * @property int|null $upgrade_requested_by
 * @property \Carbon\CarbonImmutable|null $upgrade_completed_at
 * @property string|null $upgrade_outcome
 * @property string|null $upgrade_error
 * @property string|null $updater_token_hash
 * @property \Carbon\CarbonImmutable|null $updater_token_issued_at
 * @property \Carbon\CarbonImmutable|null $updater_last_seen_at
 * @property string|null $updater_version
 * @property array<array-key, mixed>|null $unlock_snapshot
 * @property \Carbon\CarbonImmutable|null $unlock_checked_at
 * @property \Carbon\CarbonImmutable|null $unlock_check_requested_at
 * @property bool $is_active
 * @property-read \App\Models\NodeRelease|null $nodeRelease
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Node> $nodes
 * @property-read int|null $nodes_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\VpsOperation> $operations
 * @property-read int|null $operations_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNetworkMeasuredAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNetworkMeasurement($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNetworkProbeTokenHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNetworkSnapshot($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNodeReleaseId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps wherePublicAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUnlockCheckRequestedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUnlockCheckedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUnlockSnapshot($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUpdaterLastSeenAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUpdaterTokenHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUpdaterTokenIssuedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUpdaterVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUpgradeCompletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUpgradeError($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUpgradeOutcome($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUpgradeRequestId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUpgradeRequestedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUpgradeRequestedBy($value)
 * @mixin \Eloquent
 */
#[Fillable(['name', 'public_address', 'notes'])]
class Vps extends Model
{
    protected $table = 'vps';

    protected $hidden = ['network_probe_token_hash', 'updater_token_hash'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'network_snapshot' => 'array',
            'network_measurement' => 'array',
            'network_measured_at' => 'immutable_datetime',
            'unlock_snapshot' => 'array',
            'unlock_checked_at' => 'immutable_datetime',
            'unlock_check_requested_at' => 'immutable_datetime',
            'node_release_id' => 'integer',
            'upgrade_requested_at' => 'immutable_datetime',
            'upgrade_requested_by' => 'integer',
            'upgrade_completed_at' => 'immutable_datetime',
            'updater_token_issued_at' => 'immutable_datetime',
            'updater_last_seen_at' => 'immutable_datetime',
        ];
    }

    public function nodes(): HasMany
    {
        return $this->hasMany(Node::class);
    }

    /** The binary version every node on this host should run. */
    public function nodeRelease(): BelongsTo
    {
        return $this->belongsTo(NodeRelease::class);
    }

    /**
     * The upgrade phase, derived rather than stored so it cannot drift: an
     * outstanding request is pending until the updater reports an outcome.
     */
    public function upgradeState(): string
    {
        if ($this->upgrade_request_id === null) {
            return 'idle';
        }
        if ($this->upgrade_outcome !== null) {
            return $this->upgrade_outcome === 'succeeded' ? 'succeeded' : 'failed';
        }

        return 'pending';
    }

    public function hasPendingUnlockCheck(): bool
    {
        if ($this->unlock_check_requested_at === null) {
            return false;
        }

        return $this->unlock_checked_at === null
            || $this->unlock_check_requested_at->greaterThan($this->unlock_checked_at);
    }

    public function operations(): HasMany
    {
        return $this->hasMany(VpsOperation::class);
    }
}
