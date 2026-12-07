<?php

namespace App\Enums;

enum CertificateSource: string
{
    case Upload = 'upload';
    case SelfSigned = 'self_signed';
    case Dns01 = 'dns_01';

    public function autoRenews(): bool
    {
        return $this !== self::Upload;
    }

    public function label(): string
    {
        return match ($this) {
            self::Upload => '上传证书',
            self::SelfSigned => '自签证书',
            self::Dns01 => 'Cloudflare DNS-01',
        };
    }
}
