<?php

namespace App\Services\Certificates;

use App\Enums\CertificateKeyAlgorithm;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use OpenSSLCertificate;

class CertificateMaterial
{
    public function parseUploaded(string $certificatePem, string $privateKeyPem): array
    {
        $certificatePem = trim($certificatePem)."\n";
        $privateKeyPem = trim($privateKeyPem)."\n";
        $blocks = $this->extractPemBlocks($certificatePem);
        if ($blocks === []) {
            throw new InvalidArgumentException('证书 PEM 无法解析。');
        }
        $certificate = @openssl_x509_read($blocks[0]);
        if ($certificate === false || ($parsed = @openssl_x509_parse($certificate)) === false) {
            throw new InvalidArgumentException('证书 PEM 无法解析。');
        }
        foreach (array_slice($blocks, 1) as $chainPem) {
            $chainCert = @openssl_x509_read($chainPem);
            if ($chainCert === false || @openssl_x509_parse($chainCert) === false) {
                throw new InvalidArgumentException('证书链包含无法解析的证书。');
            }
        }
        if (@openssl_pkey_get_private($privateKeyPem) === false) {
            throw new InvalidArgumentException('私钥 PEM 无法解析；请使用未加密的私钥。');
        }
        if (! @openssl_x509_check_private_key($certificate, $privateKeyPem)) {
            throw new InvalidArgumentException('私钥与证书不匹配。');
        }

        $expiresAt = Carbon::createFromTimestampUTC($parsed['validTo_time_t']);
        $issuedAt = Carbon::createFromTimestampUTC($parsed['validFrom_time_t']);
        if ($expiresAt->lessThanOrEqualTo(now())) {
            throw new InvalidArgumentException('证书已过期。');
        }
        if ($issuedAt->greaterThan(now())) {
            throw new InvalidArgumentException('证书尚未生效。');
        }
        if ($parsed['issuer'] != $parsed['subject'] && count($blocks) < 2) {
            throw new InvalidArgumentException('非自签证书必须上传包含中间证书的完整证书链（fullchain）。');
        }

        $domains = [];
        foreach (explode(',', $parsed['extensions']['subjectAltName'] ?? '') as $entry) {
            [$type, $value] = array_pad(explode(':', trim($entry), 2), 2, null);
            if ($type === 'DNS' && $value !== null) {
                $domains[] = $value;
            }
        }
        if ($domains === []) {
            throw new InvalidArgumentException('证书必须包含 DNS 域名 SAN。');
        }

        return [
            'certificate_pem' => $certificatePem,
            'private_key_pem' => $privateKeyPem,
            'domains' => $this->normalizeDomains($domains),
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ];
    }

    public function generateSelfSigned(array $domains, ?CertificateKeyAlgorithm $algorithm = null): array
    {
        $domains = $this->normalizeDomains($domains);
        if ($domains === []) {
            throw new InvalidArgumentException('至少填写一个域名。');
        }

        $algorithm ??= CertificateKeyAlgorithm::default();
        $key = openssl_pkey_new($algorithm->opensslOptions());
        if ($key === false || ! openssl_pkey_export($key, $privateKeyPem)) {
            throw new \RuntimeException('无法生成证书私钥。');
        }

        $configPath = tempnam(sys_get_temp_dir(), 'nanmonee-openssl-');
        if ($configPath === false) {
            throw new \RuntimeException('无法创建临时 OpenSSL 配置。');
        }
        $san = implode(',', array_map(fn (string $domain) => 'DNS:'.$domain, $domains));
        $config = "[req]\ndistinguished_name=dn\nreq_extensions=req_ext\n[dn]\n[req_ext]\nsubjectAltName={$san}\n[v3]\nsubjectAltName={$san}\nbasicConstraints=critical,CA:false\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=serverAuth\n";
        $digest = $algorithm->digestAlgorithm();

        try {
            if (file_put_contents($configPath, $config) === false) {
                throw new \RuntimeException('无法写入临时 OpenSSL 配置。');
            }
            $csr = openssl_csr_new(['commonName' => $domains[0]], $key, [
                'config' => $configPath,
                'req_extensions' => 'req_ext',
                'digest_alg' => $digest,
            ]);
            if ($csr === false) {
                throw new \RuntimeException('无法生成自签证书请求。');
            }
            $certificate = openssl_csr_sign($csr, null, $key, 365, [
                'config' => $configPath,
                'x509_extensions' => 'v3',
                'digest_alg' => $digest,
            ], random_int(1, 9223372036854775807));
            if ($certificate === false || ! openssl_x509_export($certificate, $certificatePem)) {
                throw new \RuntimeException('无法生成自签证书。');
            }
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }

        return $this->parseUploaded($certificatePem, $privateKeyPem);
    }

    /** @return array<string, mixed>|null */
    public function inspect(?string $certificatePem): ?array
    {
        if (! is_string($certificatePem) || trim($certificatePem) === '') {
            return null;
        }

        $blocks = $this->extractPemBlocks($certificatePem);
        if ($blocks === []) {
            return null;
        }

        $rawEntries = [];
        foreach ($blocks as $index => $pem) {
            $cert = @openssl_x509_read($pem);
            if ($cert === false || ($parsed = @openssl_x509_parse($cert)) === false) {
                if ($index === 0) {
                    return null;
                }

                continue;
            }

            $subject = is_array($parsed['subject'] ?? null) ? $parsed['subject'] : [];
            $issuer = is_array($parsed['issuer'] ?? null) ? $parsed['issuer'] : [];
            $isSelfSigned = $subject !== [] && $subject == $issuer;
            $isCa = str_contains(strtoupper((string) ($parsed['extensions']['basicConstraints'] ?? '')), 'CA:TRUE');
            $validFrom = isset($parsed['validFrom_time_t']) ? Carbon::createFromTimestampUTC($parsed['validFrom_time_t']) : null;
            $validTo = isset($parsed['validTo_time_t']) ? Carbon::createFromTimestampUTC($parsed['validTo_time_t']) : null;
            $fingerprint = @openssl_x509_fingerprint($cert, 'sha256');

            $rawEntries[] = [
                'index' => $index + 1,
                'role' => $this->resolveRole($index, $isSelfSigned, $isCa),
                'subject_cn' => $this->dnPart($subject, 'CN'),
                'subject_label' => $this->formatDn($subject),
                'issuer_cn' => $this->dnPart($issuer, 'CN'),
                'issuer_o' => $this->dnPart($issuer, 'O'),
                'issuer_label' => $this->formatDn($issuer),
                'key_algorithm' => $this->describePublicKey($cert),
                'signature_algorithm' => (string) ($parsed['signatureTypeSN'] ?? $parsed['signatureTypeLN'] ?? '未知'),
                'valid_from' => $validFrom,
                'valid_to' => $validTo,
                'is_expired' => $validTo?->isPast() ?? false,
                'is_ca' => $isCa,
                'is_self_signed' => $isSelfSigned,
                'fingerprint_sha256' => is_string($fingerprint) ? strtoupper(implode(':', str_split($fingerprint, 2))) : null,
                'serial_number' => (string) ($parsed['serialNumberHex'] ?? $parsed['serialNumber'] ?? ''),
                '_subject' => $subject,
                '_issuer' => $issuer,
            ];
        }

        if ($rawEntries === []) {
            return null;
        }

        $chain = [];
        $count = count($rawEntries);
        foreach ($rawEntries as $i => $entry) {
            $nextSubject = $i + 1 < $count ? $rawEntries[$i + 1]['_subject'] : null;
            $entry['links_to_next'] = $nextSubject !== null && $entry['_issuer'] == $nextSubject;
            unset($entry['_subject'], $entry['_issuer']);
            $chain[] = $entry;
        }

        $leaf = $chain[0];
        $leafIssuerMatched = false;
        if ($count >= 2) {
            $leafIssuer = $rawEntries[0]['_issuer'];
            for ($i = 1; $i < $count; $i++) {
                if ($leafIssuer == $rawEntries[$i]['_subject']) {
                    $leafIssuerMatched = true;
                    break;
                }
            }
        }

        $anyExpired = collect($chain)->contains(fn (array $item) => $item['is_expired']);
        if ($anyExpired) {
            $chainStatus = 'expired';
            $chainStatusLabel = '存在过期证书';
        } elseif ($count === 1 && $leaf['is_self_signed']) {
            $chainStatus = 'self_signed';
            $chainStatusLabel = '自签单证';
        } elseif ($count === 1) {
            $chainStatus = 'incomplete';
            $chainStatusLabel = '缺少中间证书';
        } elseif ($leafIssuerMatched) {
            $chainStatus = 'complete';
            $chainStatusLabel = '完整';
        } else {
            $chainStatus = 'mismatch';
            $chainStatusLabel = '签发者不连续';
        }

        $issuerShort = $leaf['is_self_signed']
            ? '自签'
            : ($leaf['issuer_o'] && $leaf['issuer_cn'] && $leaf['issuer_o'] !== $leaf['issuer_cn']
                ? $leaf['issuer_o'].' ('.$leaf['issuer_cn'].')'
                : ($leaf['issuer_cn'] ?: $leaf['issuer_label']));

        return [
            'key_algorithm' => $leaf['key_algorithm'],
            'signature_algorithm' => $leaf['signature_algorithm'],
            'issuer_label' => $leaf['is_self_signed'] ? '自签' : $leaf['issuer_label'],
            'issuer_short' => $issuerShort,
            'valid_from' => $leaf['valid_from'],
            'valid_to' => $leaf['valid_to'],
            'fingerprint_sha256' => $leaf['fingerprint_sha256'],
            'serial_number' => $leaf['serial_number'],
            'is_self_signed' => $leaf['is_self_signed'],
            'chain_count' => $count,
            'chain_status' => $chainStatus,
            'chain_status_label' => $chainStatusLabel,
            'chain' => $chain,
        ];
    }

    /** @return list<string> */
    private function extractPemBlocks(string $certificatePem): array
    {
        if (! preg_match_all('/-----BEGIN CERTIFICATE-----\s+[\s\S]+?\s+-----END CERTIFICATE-----/', $certificatePem, $matches)) {
            return [];
        }

        return array_values($matches[0]);
    }

    private function describePublicKey(OpenSSLCertificate $certificate): string
    {
        $publicKey = @openssl_pkey_get_public($certificate);
        if ($publicKey === false) {
            return '未知算法';
        }
        $details = @openssl_pkey_get_details($publicKey);
        if (! is_array($details)) {
            return '未知算法';
        }

        $bits = (int) ($details['bits'] ?? 0);

        return match ($details['type'] ?? null) {
            OPENSSL_KEYTYPE_EC => match ($details['ec']['curve_name'] ?? null) {
                'prime256v1' => 'ECDSA P-256',
                'secp384r1' => 'ECDSA P-384',
                'secp521r1' => 'ECDSA P-521',
                default => 'ECDSA '.(($details['ec']['curve_name'] ?? '') ?: ($bits > 0 ? $bits.' bit' : '未知曲线')),
            },
            OPENSSL_KEYTYPE_RSA => $bits > 0 ? 'RSA '.$bits : 'RSA',
            OPENSSL_KEYTYPE_DSA => $bits > 0 ? 'DSA '.$bits : 'DSA',
            default => $bits > 0 ? '其他 ('.$bits.' bit)' : '未知算法',
        };
    }

    private function resolveRole(int $index, bool $isSelfSigned, bool $isCa): string
    {
        if ($index === 0) {
            return $isSelfSigned ? '自签证书' : '终端证书';
        }
        if ($isSelfSigned) {
            return '根证书';
        }
        if ($isCa) {
            return '中间证书';
        }

        return '链证书';
    }

    /** @param array<string, mixed> $dn */
    private function dnPart(array $dn, string $key): ?string
    {
        $value = $dn[$key] ?? null;
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /** @param array<string, mixed> $dn */
    private function formatDn(array $dn): string
    {
        $cn = $this->dnPart($dn, 'CN');
        $org = $this->dnPart($dn, 'O');
        if ($org !== null && $cn !== null && $org !== $cn) {
            return $org.' · '.$cn;
        }

        return $cn ?? $org ?? '未命名主体';
    }

    public function normalizeDomains(array $domains): array
    {
        $normalized = [];
        foreach ($domains as $domain) {
            $domain = strtolower(trim((string) $domain));
            if (! preg_match('~\A(?:\*\.)?(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z~', $domain)) {
                throw new InvalidArgumentException('证书包含无效域名：'.$domain);
            }
            $normalized[] = $domain;
        }

        return array_values(array_unique($normalized));
    }
}
