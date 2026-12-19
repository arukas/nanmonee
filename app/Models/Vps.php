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
 * @property string|null $telecom_route
 * @property string|null $unicom_route
 * @property string|null $mobile_route
 * @property int|null $ingress_mbps
 * @property int|null $egress_mbps
 * @property string|null $country_code
 * @property bool $auto_sync_public_address
 * @property string|null $observed_ip
 * @property \Carbon\CarbonImmutable|null $observed_ip_since
 * @property \Carbon\CarbonImmutable|null $observed_ip_at
 * @property-read \App\Models\NodeRelease|null $nodeRelease
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Node> $nodes
 * @property-read int|null $nodes_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\VpsOperation> $operations
 * @property-read int|null $operations_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereAutoSyncPublicAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereCountryCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereEgressMbps($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereIngressMbps($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereMobileRoute($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNetworkMeasuredAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNetworkMeasurement($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNetworkProbeTokenHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNetworkSnapshot($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNodeReleaseId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereObservedIp($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereObservedIpAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereObservedIpSince($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps wherePublicAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereTelecomRoute($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Vps whereUnicomRoute($value)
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
#[Fillable(['name', 'country_code', 'public_address', 'auto_sync_public_address', 'notes', 'telecom_route', 'unicom_route', 'mobile_route', 'ingress_mbps', 'egress_mbps'])]
class Vps extends Model
{
    public const array CARRIERS = ['telecom_route' => '电信', 'unicom_route' => '联通', 'mobile_route' => '移动'];

    private const array BACKBONES = [
        'telecom_route' => ['163', 'CN2', 'CN2 GIA'],
        'unicom_route' => ['4837', '9929'],
        'mobile_route' => ['CMI', 'CMIN2'],
    ];

    protected $table = 'vps';

    protected $attributes = [
        'auto_sync_public_address' => true,
    ];

    protected $hidden = ['network_probe_token_hash', 'updater_token_hash'];

    public static function routeOptions(string $carrier = ''): array
    {
        $others = self::BACKBONES;
        $preferred = $others[$carrier] ?? [];
        unset($others[$carrier]);

        return ['直连', '绕路', ...$preferred, ...array_merge(...array_values($others))];
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'auto_sync_public_address' => 'boolean',
            'observed_ip_since' => 'immutable_datetime',
            'observed_ip_at' => 'immutable_datetime',
            'ingress_mbps' => 'integer',
            'egress_mbps' => 'integer',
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

    /** Display only the configured, member-visible host specifications. */
    public function networkSpecs(): array
    {
        $specs = [];
        foreach (self::CARRIERS as $field => $carrier) {
            if ($this->$field !== null) {
                $specs[] = $carrier.' '.$this->$field;
            }
        }

        $rate = static fn (int $mbps): string => $mbps % 1000 === 0 ? intdiv($mbps, 1000).' Gbps' : $mbps.' Mbps';
        if ($this->ingress_mbps !== null && $this->ingress_mbps === $this->egress_mbps) {
            $specs[] = '整机带宽 '.$rate($this->ingress_mbps);
        } else {
            if ($this->ingress_mbps !== null) {
                $specs[] = '整机入站 '.$rate($this->ingress_mbps);
            }
            if ($this->egress_mbps !== null) {
                $specs[] = '整机出站 '.$rate($this->egress_mbps);
            }
        }

        return $specs;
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

    public static function ipFamily(?string $address): ?string
    {
        if (! is_string($address) || $address === '') {
            return null;
        }
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return 'ipv4';
        }
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return 'ipv6';
        }

        return null;
    }

    public function publicAddressFamily(): ?string
    {
        return self::ipFamily($this->public_address);
    }

    public function canApplyObservedIp(): bool
    {
        $publicFamily = $this->publicAddressFamily();

        return $publicFamily !== null
            && $this->observed_ip !== null
            && self::ipFamily($this->observed_ip) === $publicFamily
            && $this->observed_ip !== $this->public_address;
    }

    public function hasObservedIpMismatch(): bool
    {
        if ($this->observed_ip === null) {
            return false;
        }

        if ($this->publicAddressFamily() !== null) {
            return $this->canApplyObservedIp();
        }

        $resolved = $this->network_snapshot['ip'] ?? null;

        return is_string($resolved)
            && self::ipFamily($resolved) === self::ipFamily($this->observed_ip)
            && $resolved !== $this->observed_ip;
    }

    public function operations(): HasMany
    {
        return $this->hasMany(VpsOperation::class);
    }
}
