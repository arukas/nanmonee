<?php

namespace App\Services\Certificates;

use Illuminate\Support\Facades\Http;
use Throwable;

class CloudflareDns
{
    public function createTxt(string $zoneId, string $token, string $name, string $value): string
    {
        try {
            $response = Http::baseUrl(config('certificates.cloudflare_api'))
                ->withoutRedirecting()
                ->withToken($token)
                ->timeout(30)
                ->post('/zones/'.$zoneId.'/dns_records', [
                    'type' => 'TXT',
                    'name' => $name,
                    'content' => $value,
                    'ttl' => 60,
                ]);
        } catch (Throwable) {
            throw new CertificateIssuanceException('无法连接 Cloudflare API。');
        }

        $id = $response->json('result.id');
        if (! $response->successful() || $response->json('success') !== true || ! is_string($id) || $id === '') {
            throw new CertificateIssuanceException('Cloudflare TXT 记录创建失败（HTTP '.$response->status().'）。');
        }

        return $id;
    }

    public function deleteTxt(string $zoneId, string $token, string $recordId): void
    {
        try {
            $response = Http::baseUrl(config('certificates.cloudflare_api'))
                ->withoutRedirecting()
                ->withToken($token)
                ->timeout(30)
                ->delete('/zones/'.$zoneId.'/dns_records/'.$recordId);
        } catch (Throwable) {
            throw new CertificateIssuanceException('无法连接 Cloudflare API 清理 TXT 记录。');
        }

        if ($response->status() === 404) {
            return;
        }
        if (! $response->successful() || $response->json('success') !== true) {
            throw new CertificateIssuanceException('Cloudflare TXT 记录清理失败（HTTP '.$response->status().'）。');
        }
    }

    public function waitUntilVisible(string $name, string $value): void
    {
        $timeout = (int) config('certificates.dns_timeout_seconds');
        if ($timeout <= 0) {
            throw new CertificateIssuanceException('DNS 记录传播超时。');
        }

        $deadline = microtime(true) + $timeout;
        do {
            $records = @dns_get_record($name, DNS_TXT) ?: [];
            foreach ($records as $record) {
                if (($record['txt'] ?? null) === $value) {
                    return;
                }
            }
            if (microtime(true) >= $deadline) {
                throw new CertificateIssuanceException('DNS 记录传播超时。');
            }
            sleep(min((int) config('certificates.dns_poll_seconds'), (int) ceil($deadline - microtime(true))));
        } while (true);
    }
}
