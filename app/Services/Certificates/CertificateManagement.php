<?php

namespace App\Services\Certificates;

use App\Enums\CertificateSource;
use App\Jobs\RenewCertificate;
use App\Models\Certificate;
use App\Models\CertificateOperation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CertificateManagement
{
    public function __construct(private CertificateMaterial $material)
    {
    }

    public function create(User $actor, array $data): Certificate
    {
        $source = CertificateSource::from($data['source']);
        $keyAlgorithm = $data['key_algorithm'];
        $contents = match ($source) {
            CertificateSource::Upload => $data['uploaded_material'],
            CertificateSource::SelfSigned => $this->material->generateSelfSigned($data['domains'], $keyAlgorithm),
            CertificateSource::Dns01 => [],
        };
        $certificate = DB::transaction(function () use ($actor, $data, $source, $keyAlgorithm, $contents): Certificate {
            $certificate = Certificate::forceCreate([
                'name' => $data['name'],
                'source' => $source,
                'key_algorithm' => $keyAlgorithm,
                'domains' => $contents['domains'] ?? $data['domains'],
                'status' => $source === CertificateSource::Dns01 ? 'pending' : 'active',
                'revision' => 1,
                'cloudflare_zone_id' => $source === CertificateSource::Dns01 ? $data['cloudflare_zone_id'] : null,
                'cloudflare_token' => $source === CertificateSource::Dns01 ? $data['cloudflare_token'] : null,
                ...$contents,
            ]);
            $this->recordOperation($actor, $certificate, 'created');

            return $certificate;
        }, 5);
        if ($source === CertificateSource::Dns01) {
            RenewCertificate::dispatch($certificate->id)->afterCommit();
        }

        return $certificate;
    }

    public function update(User $actor, Certificate $certificate, array $data): void
    {
        $contents = $data['uploaded_material'];
        DB::transaction(function () use ($actor, $data, $certificate, $contents): void {
            DB::table('certificates')->where('id', $certificate->id)->update(['id' => DB::raw('id')]);
            $certificate->refresh();
            if ($contents !== null) {
                $replacement = new Certificate(['domains' => $contents['domains']]);
                foreach ($certificate->nodes as $node) {
                    if (! $replacement->covers($node->server_name)) {
                        throw ValidationException::withMessages(['certificate_pem' => '新证书不再覆盖节点 '.$node->name.' 的 SNI，请先调整节点或保留原域名。']);
                    }
                }
            }

            $before = $this->snapshot($certificate);
            $certificate->name = $data['name'];
            if ($certificate->source->autoRenews() && $data['update_key_algorithm']) {
                $certificate->key_algorithm = $data['key_algorithm'];
            }
            if ($certificate->source === CertificateSource::Dns01) {
                $certificate->cloudflare_zone_id = $data['cloudflare_zone_id'];
                $token = $data['cloudflare_token'] ?? null;
                if (is_string($token) && $token !== '') {
                    $certificate->cloudflare_token = $token;
                }
            }
            if ($contents !== null) {
                $certificate->forceFill([
                    ...$contents,
                    'status' => 'active',
                    'last_error' => null,
                    'revision' => $certificate->revision + 1,
                ]);
            }
            if ($certificate->isDirty()) {
                $certificate->save();
                $this->recordOperation($actor, $certificate, 'updated', $before);
            }
        }, 5);
    }

    public function queueRenewal(User $actor, Certificate $certificate): array
    {
        if (! $certificate->source->autoRenews()) {
            throw ValidationException::withMessages(['certificate' => '上传证书不自动续期，请在编辑页上传新证书。']);
        }

        $operation = DB::transaction(fn () => $this->recordOperation($actor, $certificate, 'renewal_queued'), 5);
        RenewCertificate::dispatch($certificate->id)->afterCommit();

        return ['operation_id' => $operation, 'current_revision' => $certificate->revision];
    }

    public function remove(User $actor, Certificate $certificate): void
    {
        DB::transaction(function () use ($actor, $certificate): void {
            $certificate->refresh();
            if ($certificate->nodes()->exists()) {
                throw ValidationException::withMessages(['certificate' => '仍有节点使用此证书，请先更改节点证书。']);
            }
            $this->recordOperation($actor, $certificate, 'deleted');
            $certificate->delete();
        }, 5);
    }

    private function snapshot(Certificate $certificate): array
    {
        return [
            'name' => $certificate->name,
            'source' => $certificate->source->value,
            'key_algorithm' => $certificate->key_algorithm?->value,
            'domains' => $certificate->domains,
            'status' => $certificate->status,
            'expires_at' => $certificate->expires_at?->toIso8601String(),
            'revision' => $certificate->revision,
            'cloudflare_zone_id' => $certificate->cloudflare_zone_id,
        ];
    }

    private function recordOperation(User $actor, Certificate $certificate, string $action, ?array $before = null): int
    {
        return CertificateOperation::create([
            'certificate_id' => $certificate->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $this->snapshot($certificate),
        ])->id;
    }
}
