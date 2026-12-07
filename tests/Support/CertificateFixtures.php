<?php

namespace Tests\Support;

trait CertificateFixtures
{
    private function x509ChainMaterial(): array
    {
        $caKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $leafKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($caKey);
        $this->assertNotFalse($leafKey);
        $this->assertTrue(openssl_pkey_export($leafKey, $leafPrivateKey));
        $configPath = tempnam(sys_get_temp_dir(), 'nanmonee-test-chain-');
        $this->assertNotFalse($configPath);
        file_put_contents($configPath, "[req]\ndistinguished_name=dn\nreq_extensions=leaf_req\n[dn]\n[ca]\nbasicConstraints=critical,CA:true\nkeyUsage=critical,keyCertSign,cRLSign\n[leaf_req]\nsubjectAltName=DNS:node.example.com\n[leaf]\nsubjectAltName=DNS:node.example.com\nbasicConstraints=critical,CA:false\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=serverAuth\n");

        try {
            $caCsr = openssl_csr_new(['commonName' => 'Nanmonee Test Root'], $caKey, ['config' => $configPath]);
            $ca = openssl_csr_sign($caCsr, null, $caKey, 2, ['config' => $configPath, 'x509_extensions' => 'ca'], 1001);
            $this->assertNotFalse($ca);
            $leafCsr = openssl_csr_new(['commonName' => 'node.example.com'], $leafKey, ['config' => $configPath, 'req_extensions' => 'leaf_req']);
            $leaf = openssl_csr_sign($leafCsr, $ca, $caKey, 2, ['config' => $configPath, 'x509_extensions' => 'leaf'], 1002);
            $this->assertNotFalse($leaf);
            $this->assertTrue(openssl_x509_export($ca, $caPem));
            $this->assertTrue(openssl_x509_export($leaf, $leafPem));
        } finally {
            unlink($configPath);
        }

        return [
            'certificate_pem' => $leafPem.$caPem,
            'leaf_pem' => $leafPem,
            'private_key_pem' => $leafPrivateKey,
        ];
    }

    private function x509Material(array $domains = ['node.example.com'], int $days = 2, ?string $existingPrivateKey = null): array
    {
        if ($existingPrivateKey === null) {
            $key = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'prime256v1',
            ]);
            $this->assertNotFalse($key);
            $this->assertTrue(openssl_pkey_export($key, $privateKey));
        } else {
            $key = openssl_pkey_get_private($existingPrivateKey);
            $this->assertNotFalse($key);
            $privateKey = $existingPrivateKey;
        }

        $configPath = tempnam(sys_get_temp_dir(), 'nanmonee-test-openssl-');
        $this->assertNotFalse($configPath);
        $san = implode(',', array_map(fn (string $domain) => 'DNS:'.$domain, $domains));
        file_put_contents($configPath, "[req]\ndistinguished_name=dn\nreq_extensions=req_ext\n[dn]\n[req_ext]\nsubjectAltName={$san}\n[v3]\nsubjectAltName={$san}\nbasicConstraints=critical,CA:false\nkeyUsage=critical,digitalSignature\nextendedKeyUsage=serverAuth\n");

        try {
            $csr = openssl_csr_new(['commonName' => $domains[0]], $key, [
                'config' => $configPath,
                'req_extensions' => 'req_ext',
                'digest_alg' => 'sha256',
            ]);
            $this->assertNotFalse($csr);
            $certificate = openssl_csr_sign($csr, null, $key, $days, [
                'config' => $configPath,
                'x509_extensions' => 'v3',
                'digest_alg' => 'sha256',
            ], random_int(1, 2147483647));
            $this->assertNotFalse($certificate);
            $this->assertTrue(openssl_x509_export($certificate, $certificatePem));
        } finally {
            unlink($configPath);
        }

        return ['certificate_pem' => $certificatePem, 'private_key_pem' => $privateKey];
    }
}
