<?php

namespace App\Enums;

use skoerfgen\ACMECert\ACMECert;

enum CertificateKeyAlgorithm: string
{
    case EcdsaP384 = 'ecdsa_p384';
    case Rsa2048 = 'rsa_2048';
    case Rsa3072 = 'rsa_3072';
    case Rsa4096 = 'rsa_4096';

    public static function default(): self
    {
        return self::EcdsaP384;
    }

    public function label(): string
    {
        return match ($this) {
            self::EcdsaP384 => 'ECDSA P-384',
            self::Rsa2048 => 'RSA 2048',
            self::Rsa3072 => 'RSA 3072',
            self::Rsa4096 => 'RSA 4096',
        };
    }

    /** @return array<string, mixed> */
    public function opensslOptions(): array
    {
        return match ($this) {
            self::EcdsaP384 => [
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'secp384r1',
            ],
            self::Rsa2048 => [
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'private_key_bits' => 2048,
            ],
            self::Rsa3072 => [
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'private_key_bits' => 3072,
            ],
            self::Rsa4096 => [
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'private_key_bits' => 4096,
            ],
        };
    }

    public function digestAlgorithm(): string
    {
        return match ($this) {
            self::EcdsaP384 => 'sha384',
            self::Rsa2048, self::Rsa3072, self::Rsa4096 => 'sha256',
        };
    }

    public function generateAcmeKey(ACMECert $acme): string
    {
        return match ($this) {
            self::EcdsaP384 => $acme->generateECKey('P-384'),
            self::Rsa2048 => $acme->generateRSAKey(2048),
            self::Rsa3072 => $acme->generateRSAKey(3072),
            self::Rsa4096 => $acme->generateRSAKey(4096),
        };
    }
}
