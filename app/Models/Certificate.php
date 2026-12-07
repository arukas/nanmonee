<?php

namespace App\Models;

use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateSource;
use App\Services\Certificates\CertificateMaterial;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property CertificateSource $source
 * @property array<array-key, mixed> $domains
 * @property string|null $certificate_pem
 * @property string|null $private_key_pem
 * @property string|null $cloudflare_token
 * @property string|null $cloudflare_zone_id
 * @property string|null $acme_account_key
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $issued_at
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $last_attempt_at
 * @property string|null $last_error
 * @property int $revision
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property CertificateKeyAlgorithm|null $key_algorithm
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Node> $nodes
 * @property-read int|null $nodes_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\CertificateOperation> $operations
 * @property-read int|null $operations_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereAcmeAccountKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereCertificatePem($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereCloudflareToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereCloudflareZoneId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereDomains($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereExpiresAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereIssuedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereKeyAlgorithm($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereLastAttemptAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereLastError($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate wherePrivateKeyPem($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereRevision($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereSource($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Certificate whereUpdatedAt($value)
 * @mixin \Eloquent
 */
#[Fillable(['name', 'source', 'key_algorithm', 'domains', 'certificate_pem', 'private_key_pem', 'cloudflare_token', 'cloudflare_zone_id', 'acme_account_key', 'status', 'issued_at', 'expires_at', 'last_attempt_at', 'last_error', 'revision'])]
#[Hidden(['private_key_pem', 'cloudflare_token', 'acme_account_key'])]
class Certificate extends Model
{
    public const int RENEW_BEFORE_DAYS = 30;

    private ?string $inspectionCacheHash = null;

    /** @var array<string, mixed>|null */
    private ?array $inspectionCache = null;

    public function nodes(): HasMany
    {
        return $this->hasMany(Node::class);
    }

    public function operations(): HasMany
    {
        return $this->hasMany(CertificateOperation::class);
    }

    public function covers(string $serverName): bool
    {
        $serverName = strtolower($serverName);
        foreach ($this->domains ?? [] as $domain) {
            $domain = strtolower($domain);
            if ($domain === $serverName) {
                return true;
            }
            if (! str_starts_with($domain, '*.')) {
                continue;
            }
            $suffix = substr($domain, 1);
            $label = str_ends_with($serverName, $suffix)
                ? substr($serverName, 0, -strlen($suffix))
                : '';

            if ($label !== '' && ! str_contains($label, '.')) {
                return true;
            }
        }

        return false;
    }

    public function usable(): bool
    {
        return $this->status === 'active'
            && ! empty($this->certificate_pem)
            && ! empty($this->private_key_pem)
            && $this->expires_at !== null;
    }

    public function needsRenewal(): bool
    {
        return $this->usable()
            && $this->source->autoRenews()
            && $this->expires_at->lessThanOrEqualTo(now()->addDays(self::RENEW_BEFORE_DAYS));
    }

    public function effectiveKeyAlgorithm(): CertificateKeyAlgorithm
    {
        return $this->key_algorithm ?? CertificateKeyAlgorithm::default();
    }

    /** @return array<string, mixed>|null */
    public function inspection(): ?array
    {
        $pem = $this->certificate_pem;
        if (! is_string($pem) || trim($pem) === '') {
            return null;
        }
        $hash = md5($pem);
        if ($this->inspectionCacheHash !== $hash) {
            $this->inspectionCacheHash = $hash;
            $this->inspectionCache = app(CertificateMaterial::class)->inspect($pem);
        }

        return $this->inspectionCache;
    }

    protected function casts(): array
    {
        return [
            'source' => CertificateSource::class,
            'key_algorithm' => CertificateKeyAlgorithm::class,
            'domains' => 'array',
            'private_key_pem' => 'encrypted',
            'cloudflare_token' => 'encrypted',
            'acme_account_key' => 'encrypted',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'revision' => 'integer',
        ];
    }
}
