<?php

namespace Tests\Support;

use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class RuntimeProbeJob implements ShouldQueue
{
    use Batchable;
    use Queueable;

    public function __construct(private readonly ?string $probeTag = null)
    {
    }

    public function tags(): array
    {
        return $this->probeTag === null ? [] : [$this->probeTag];
    }

    public function handle(): void
    {
        $suffix = $this->probeTag === null ? '' : ':'.$this->probeTag;
        if (Cache::increment('job-attempts'.$suffix) === 1) {
            throw new RuntimeException('Expected runtime probe retry.');
        }
        Cache::put('job-result'.$suffix, 'ok', 60);
    }
}
