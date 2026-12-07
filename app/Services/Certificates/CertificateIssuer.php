<?php

namespace App\Services\Certificates;

use App\Enums\CertificateSource;
use App\Models\Certificate;
use InvalidArgumentException;
use Throwable;

class CertificateIssuer
{
    public function __construct(
        private CertificateMaterial $material,
        private AcmeCertificateIssuer $acme,
    ) {
    }

    public function issue(Certificate $certificate): Certificate
    {
        if (! $certificate->source->autoRenews()) {
            throw new CertificateIssuanceException('上传证书不能自动续期，请上传新证书。');
        }

        $certificate->forceFill(['last_attempt_at' => now()])->save();
        try {
            $material = $certificate->source === CertificateSource::SelfSigned
                ? $this->material->generateSelfSigned($certificate->domains, $certificate->effectiveKeyAlgorithm())
                : $this->acme->issue($certificate);

            foreach ($certificate->nodes as $node) {
                if (! collect($material['domains'])->contains(fn (string $domain) => $this->covers($domain, $node->server_name))) {
                    throw new CertificateIssuanceException('新证书不再覆盖节点 '.$node->name.' 的 SNI，已保留原证书。');
                }
            }

            $certificate->forceFill([
                ...$material,
                'status' => 'active',
                'last_error' => null,
                'revision' => $certificate->revision + ($certificate->usable() ? 1 : 0),
            ])->save();

            return $certificate->fresh();
        } catch (Throwable $exception) {
            $safe = $exception instanceof CertificateIssuanceException || $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : '证书签发失败，请稍后重试。';
            $certificate->forceFill([
                'status' => $certificate->usable() ? 'active' : 'failed',
                'last_error' => $safe,
            ])->save();

            throw new CertificateIssuanceException($safe);
        }
    }

    private function covers(string $pattern, string $serverName): bool
    {
        return (new Certificate(['domains' => [$pattern]]))->covers($serverName);
    }
}
