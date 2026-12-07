<?php

namespace App\Services\Certificates;

use App\Enums\CertificateSource;
use App\Models\Certificate;
use skoerfgen\ACMECert\ACMECert;
use skoerfgen\ACMECert\ACME_Exception;
use Throwable;

class AcmeCertificateIssuer
{
    public function __construct(
        private ACMECert $acme,
        private CloudflareDns $dns,
        private CertificateMaterial $material,
    ) {
    }

    public function issue(Certificate $certificate): array
    {
        if ($certificate->source !== CertificateSource::Dns01 || ! $certificate->cloudflare_zone_id || ! $certificate->cloudflare_token) {
            throw new CertificateIssuanceException('DNS-01 证书缺少 Cloudflare 配置。');
        }

        try {
            $this->acme->setLogger(false);
            $accountKey = $certificate->acme_account_key ?: $this->acme->generateECKey('P-384');
            $this->acme->loadAccountKey($accountKey);
            $this->acme->register(true);
            $privateKey = $certificate->effectiveKeyAlgorithm()->generateAcmeKey($this->acme);
            $domains = [];
            foreach ($certificate->domains as $domain) {
                $domains[$domain] = ['challenge' => 'dns-01'];
            }
            $chain = $this->acme->getCertificateChain($privateKey, $domains, function (array $challenge) use ($certificate): callable {
                $recordId = $this->dns->createTxt(
                    $certificate->cloudflare_zone_id,
                    $certificate->cloudflare_token,
                    $challenge['key'],
                    $challenge['value'],
                );
                try {
                    $this->dns->waitUntilVisible($challenge['key'], $challenge['value']);
                } catch (Throwable $exception) {
                    try {
                        $this->dns->deleteTxt($certificate->cloudflare_zone_id, $certificate->cloudflare_token, $recordId);
                    } catch (Throwable) {
                    }
                    throw $exception;
                }

                return function () use ($certificate, $recordId): void {
                    $this->dns->deleteTxt($certificate->cloudflare_zone_id, $certificate->cloudflare_token, $recordId);
                };
            });

            $material = $this->material->parseUploaded($chain, $privateKey);
            $requestedDomains = array_values($certificate->domains);
            $actualDomains = $material['domains'];
            sort($requestedDomains);
            sort($actualDomains);
            if ($actualDomains !== $requestedDomains) {
                throw new CertificateIssuanceException('CA 返回的证书域名与申请不一致。');
            }

            return [...$material, 'acme_account_key' => $accountKey];
        } catch (CertificateIssuanceException $exception) {
            throw $exception;
        } catch (ACME_Exception $exception) {
            $type = $exception->getType();
            $safeType = is_string($type) && preg_match('~\A[a-z0-9:._-]{1,200}\z~i', $type) ? '（'.$type.'）' : '';
            throw new CertificateIssuanceException('ACME 签发失败'.$safeType.'。');
        } catch (Throwable) {
            throw new CertificateIssuanceException('ACME 签发失败，请检查域名、Cloudflare 权限和 CA 状态。');
        }
    }
}
