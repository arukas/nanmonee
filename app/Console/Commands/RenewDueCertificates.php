<?php

namespace App\Console\Commands;

use App\Enums\CertificateSource;
use App\Jobs\RenewCertificate;
use App\Models\Certificate;
use Illuminate\Console\Command;

class RenewDueCertificates extends Command
{
    protected $signature = 'certificates:renew-due';

    protected $description = 'Queue certificate issuance retries and renewals due within thirty days';

    public function handle(): int
    {
        $count = 0;
        Certificate::whereIn('source', [CertificateSource::SelfSigned->value, CertificateSource::Dns01->value])
            ->eachById(function (Certificate $certificate) use (&$count): void {
                $initialRetry = $certificate->source === CertificateSource::Dns01
                    && ! $certificate->usable()
                    && in_array($certificate->status, ['pending', 'failed'], true);
                $recentAttempt = $certificate->last_attempt_at?->greaterThan(now()->subHour()) ?? false;
                if ((! $certificate->needsRenewal() && ! $initialRetry) || $recentAttempt) {
                    return;
                }

                RenewCertificate::dispatch($certificate->id);
                $count++;
            });

        $this->info('Queued '.$count.' certificate renewal(s).');

        return self::SUCCESS;
    }
}
