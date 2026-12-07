<?php

namespace App\Console\Commands;

use App\Enums\ResetMode;
use App\Models\MemberAssignment;
use App\Services\MemberAssignmentService;
use Illuminate\Console\Command;
use Throwable;

class ResetDueUsage extends Command
{
    protected $signature = 'usage:reset-due';

    protected $description = '按业务时区检查到期的流量周期，补跑并保留重置记录';

    public function handle(MemberAssignmentService $assignments): int
    {
        $count = 0;
        $failed = false;
        MemberAssignment::whereNull('revoked_at')
            ->whereHas('plan', fn ($query) => $query->where('reset_mode', '!=', ResetMode::Never->value))
            ->where(fn ($query) => $query->whereNull('next_reset_at')->orWhere('next_reset_at', '<=', now()))
            ->whereHas('member', fn ($query) => $query->where('is_admin', false))->with('member')
            ->chunkById(100, function ($rows) use ($assignments, &$count, &$failed): void {
                foreach ($rows as $assignment) {
                    try {
                        $count += (int) $assignments->resetAutomatically($assignment->member);
                    } catch (Throwable $exception) {
                        $failed = true;
                        report($exception);
                        $this->error('分配 '.$assignment->id.' 自动重置失败，保留原用量，等待下次重试。');
                    }
                }
            });
        $this->info('自动重置 '.$count.' 个分配。');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
