<?php

namespace App\Jobs;

use App\Models\Certificate;
use App\Services\Certificates\CertificateIssuer;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RenewCertificate implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $certificateId)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->certificateId;
    }

    public function handle(CertificateIssuer $issuer): void
    {
        $certificate = Certificate::find($this->certificateId);
        if ($certificate === null || ! $certificate->source->autoRenews()) {
            return;
        }

        $issuer->issue($certificate);
    }
}
