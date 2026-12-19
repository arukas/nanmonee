<?php

namespace App\Models;

use App\Enums\NodeProtocol;
use App\NodeApi\WarpConfig;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Arr;

/**
 * @property int $id
 * @property int $vps_id
 * @property int|null $certificate_id
 * @property string $name
 * @property NodeProtocol $protocol
 * @property string|null $transport
 * @property int $port
 * @property string|null $connect_address
 * @property string $server_name
 * @property string|null $handshake_address
 * @property int|null $handshake_port
 * @property string|null $reality_private_key
 * @property string|null $reality_public_key
 * @property string|null $reality_short_id
 * @property string|null $tls_certificate_path
 * @property string|null $tls_private_key_path
 * @property int $sort_order
 * @property bool $is_active
 * @property string $api_key
 * @property string $api_key_hash
 * @property int $api_key_version
 * @property \Illuminate\Support\Carbon $api_key_rotated_at
 * @property \Illuminate\Support\Carbon|null $last_seen_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property numeric $traffic_multiplier
 * @property array<array-key, mixed>|null $outbound_rules
 * @property int|null $connect_port
 * @property string|null $hysteria2_ports
 * @property string|null $hysteria2_obfs_password
 * @property int|null $hysteria2_up_mbps
 * @property int|null $hysteria2_down_mbps
 * @property array<array-key, mixed>|null $warp_config
 * @property string|null $unlock_protocol
 * @property string|null $last_seen_ip
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\AccessGroup> $accessGroups
 * @property-read int|null $access_groups_count
 * @property-read \App\Models\Certificate|null $certificate
 * @property-read \App\Models\NodeSystemStatus|null $systemStatus
 * @property-read \App\Models\Vps $vps
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereApiKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereApiKeyHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereApiKeyRotatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereApiKeyVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereCertificateId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereConnectAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereConnectPort($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereHandshakeAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereHandshakePort($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereHysteria2DownMbps($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereHysteria2ObfsPassword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereHysteria2Ports($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereHysteria2UpMbps($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereLastSeenAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereLastSeenIp($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereOutboundRules($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node wherePort($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereProtocol($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereRealityPrivateKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereRealityPublicKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereRealityShortId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereServerName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereSortOrder($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereTlsCertificatePath($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereTlsPrivateKeyPath($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereTrafficMultiplier($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereTransport($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereUnlockProtocol($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereVpsId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Node whereWarpConfig($value)
 * @mixin \Eloquent
 */
#[Fillable(['name', 'protocol', 'port', 'connect_address', 'connect_port', 'hysteria2_ports', 'hysteria2_obfs_password', 'hysteria2_up_mbps', 'hysteria2_down_mbps', 'server_name', 'handshake_address', 'handshake_port', 'certificate_id', 'tls_certificate_path', 'tls_private_key_path', 'traffic_multiplier', 'sort_order', 'is_active', 'outbound_rules', 'warp_config'])]
#[Hidden(['reality_private_key', 'reality_short_id', 'api_key', 'api_key_hash', 'hysteria2_obfs_password', 'warp_config'])]
class Node extends Model
{
    public const int COMMUNICATION_TIMEOUT_SECONDS = 180;

    public function hasRecentCommunication(): bool
    {
        return $this->last_seen_at?->greaterThan(now()->subSeconds(self::COMMUNICATION_TIMEOUT_SECONDS)) ?? false;
    }

    public function vps(): BelongsTo
    {
        return $this->belongsTo(Vps::class);
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class);
    }

    /**
     * The effective client address: the node override when set, otherwise the
     * public address of its VPS. `server_name` never participates.
     */
    public function connectionAddress(): string
    {
        return $this->connect_address ?? $this->vps->public_address;
    }

    public function connectionPort(): int
    {
        return $this->connect_port ?? $this->port;
    }

    /** The newest sysinfo sample this node reported. */
    public function systemStatus(): HasOne
    {
        return $this->hasOne(NodeSystemStatus::class);
    }

    public function accessGroups(): BelongsToMany
    {
        return $this->belongsToMany(AccessGroup::class);
    }

    public function hysteria2ObfsType(): string
    {
        return $this->getRawOriginal('hysteria2_obfs_password') === null ? 'none' : 'salamander';
    }

    /** @return array<string, mixed> */
    public function auditSnapshot(): array
    {
        $fresh = $this->fresh() ?? $this;

        return [
            ...Arr::only($fresh->getAttributes(), ['vps_id', 'name', 'protocol', 'port', 'connect_address', 'server_name', 'handshake_address', 'handshake_port', 'certificate_id', 'tls_certificate_path', 'tls_private_key_path', 'sort_order', 'is_active', 'reality_public_key', 'api_key_version', 'api_key_rotated_at']),
            'traffic_multiplier' => $fresh->traffic_multiplier,
            'access_group_ids' => $fresh->accessGroups()->orderBy('access_groups.id')->pluck('access_groups.id')->all(),
            'outbound_rules' => $fresh->outbound_rules,
            'connect_port' => $fresh->connect_port,
            'warp_summary' => WarpConfig::summary($fresh->warp_config),
            'hysteria2_ports' => $fresh->hysteria2_ports,
            ...($fresh->getRawOriginal('protocol') === NodeProtocol::Hysteria2->value ? ['hysteria2_obfs_type' => $fresh->hysteria2ObfsType()] : []),
            'hysteria2_up_mbps' => $fresh->hysteria2_up_mbps,
            'hysteria2_down_mbps' => $fresh->hysteria2_down_mbps,
        ];
    }

    protected function casts(): array
    {
        return [
            'protocol' => NodeProtocol::class,
            'port' => 'integer',
            'connect_port' => 'integer',
            'hysteria2_up_mbps' => 'integer',
            'hysteria2_down_mbps' => 'integer',
            'warp_config' => 'encrypted:array',
            'handshake_port' => 'integer',
            'traffic_multiplier' => 'decimal:2',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'reality_private_key' => 'encrypted',
            'reality_short_id' => 'encrypted',
            'hysteria2_obfs_password' => 'encrypted',
            'api_key' => 'encrypted',
            'api_key_version' => 'integer',
            'api_key_rotated_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'outbound_rules' => 'array',
        ];
    }
}
