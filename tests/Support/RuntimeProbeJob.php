<?php

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class RuntimeProbeJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        if (Cache::increment('job-attempts') === 1) {
            throw new RuntimeException('Expected runtime probe retry.');
        }
        Cache::put('job-result', 'ok', 60);
    }
}
