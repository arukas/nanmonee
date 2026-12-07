<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Bus\BatchRepository;
use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Jobs\RetryFailedJob;

class HorizonRetries
{
    public function __construct(private JobRepository $jobs, private BatchRepository $batches)
    {
    }

    public function job(User $actor, string $id, ?string $callId = null): array
    {
        $job = $this->jobs->findFailed($id);
        if ($job === null) {
            return ['exists' => false, 'accepted' => false];
        }

        return ['exists' => true, 'accepted' => $this->dispatch($actor, $job, $callId)];
    }

    public function batch(User $actor, string $id, ?string $callId = null): ?array
    {
        $batch = $this->batches->find($id);
        if ($batch === null) {
            return null;
        }

        $accepted = 0;
        $skipped = 0;
        foreach ($this->jobs->getJobs($batch->failedJobIds) as $job) {
            $payload = json_decode($job->payload);
            if (! isset($payload->retry_of) && $job->status === 'failed' && $this->dispatch($actor, $job, $callId)) {
                $accepted++;
            } else {
                $skipped++;
            }
        }

        return ['accepted_count' => $accepted, 'skipped_count' => $skipped];
    }

    private function dispatch(User $actor, object $job, ?string $callId): bool
    {
        if (json_decode(($job->retried_by ?? null) ?: '[]', true)) {
            return false;
        }

        // Claim before pushing to Redis so a disconnect cannot cause a second retry.
        $claimed = DB::table('admin_horizon_retry_requests')->insertOrIgnore([
            'job_id' => $job->id,
            'admin_mcp_call_id' => $callId,
            'actor_id' => $actor->id,
            'created_at' => now(),
        ]);

        if (! $claimed) {
            return false;
        }

        dispatch(new RetryFailedJob($job->id));

        return true;
    }
}
