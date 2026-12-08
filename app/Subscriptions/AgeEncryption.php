<?php

namespace App\Subscriptions;

use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

class AgeEncryption
{
    public static function encrypt(string $publicKey, string $body): string
    {
        $process = self::run($publicKey, $body);
        abort_unless($process->isSuccessful(), 503, '订阅加密暂不可用。');

        return $process->getOutput();
    }

    public static function validateRecipient(string $publicKey): void
    {
        if (! self::run($publicKey, '')->isSuccessful()) {
            throw ValidationException::withMessages(['age_public_key' => '请输入有效的 age X25519 公钥。']);
        }
    }

    private static function run(string $publicKey, string $body): Process
    {
        abort_unless(is_executable('/usr/bin/age'), 503, '订阅加密暂不可用。');
        $process = new Process(['/usr/bin/age', '--encrypt', '--armor', '--recipient', $publicKey], input: $body, timeout: 5);
        $process->run();

        return $process;
    }
}
