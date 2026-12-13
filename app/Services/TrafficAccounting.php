<?php

namespace App\Services;

use App\Models\MemberAssignment;
use App\Models\MemberAssignmentOperation;
use App\Models\Node;
use App\Models\NodeTrafficBatch;
use App\Models\SiteResetSetting;
use App\Models\TrafficDailyUsage;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class TrafficAccounting
{
    public function __construct(private MemberAssignmentService $assignments)
    {
    }

    public function receive(Node $node, array $report): NodeTrafficBatch
    {
        $hash = hash('sha256', json_encode($report, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($node, $report, $hash): NodeTrafficBatch {
            // SQLite needs a writer lock before reading receipts or counters.
            DB::table('nodes')->where('id', $node->id)->update(['id' => DB::raw('id')]);
            $existing = NodeTrafficBatch::where('node_id', $node->id)->where('batch_id', $report['batch_id'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->payload_hash, $hash), 409);

                return $existing;
            }

            $multiplier = BigDecimal::of(Node::whereKey($node->id)->value('traffic_multiplier'));
            $ids = array_column($report['entries'], 'user_id');
            abort_unless(DB::table('node_traffic_grants')->where('node_id', $node->id)->whereIn('user_id', $ids)->count() === count($ids), 422);
            $members = DB::table('users')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($members->count() === count($ids) && ! $members->contains('is_admin', true), 422);
            $assignments = MemberAssignment::whereIn('user_id', $ids)->orderBy('user_id')->lockForUpdate()->get()->keyBy('user_id');
            abort_unless($assignments->count() === count($ids), 422);
            $setting = SiteResetSetting::findOrFail(1);
            $received = CarbonImmutable::now();
            $assignments->load('plan');
            // Settle a missed Monday before attributing receipts to the new period.
            foreach ($assignments as $assignment) {
                if ($assignment->weeklyResetDue($received)) {
                    $this->assignments->resetLockedAssignment($assignment, $setting, $received);
                }
            }
            $resets = DB::table('member_assignment_operations')->selectRaw('assignment_id, MAX(id) as id')
                ->whereIn('assignment_id', $assignments->pluck('id'))->whereIn('action', MemberAssignmentOperation::RESET_ACTIONS)
                ->groupBy('assignment_id')->pluck('id', 'assignment_id');
            $date = $received->setTimezone($setting->business_timezone)->toDateString();
            $entries = [];
            foreach ($report['entries'] as $entry) {
                $assignment = $assignments[$entry['user_id']];
                $upload = $this->scale($entry['upload_bytes'], $multiplier);
                $download = $this->scale($entry['download_bytes'], $multiplier);
                if (($upload || $download) && $assignment->plan->fiveHourQuotaBytes() !== null) {
                    if (! $assignment->fiveHourResetsAt($received)) {
                        $assignment->five_hour_started_at = $received;
                        $assignment->five_hour_used_bytes = 0;
                    }
                    $assignment->five_hour_used_bytes = $this->add($this->add($assignment->five_hour_used_bytes, $upload), $download);
                }
                // Delayed traffic remains billable after expiry, revocation or group changes.
                $assignment->forceFill([
                    'upload_bytes' => $this->add($assignment->upload_bytes, $upload),
                    'download_bytes' => $this->add($assignment->download_bytes, $download),
                ])->save();
                $daily = TrafficDailyUsage::firstOrNew(['node_id' => $node->id, 'user_id' => $entry['user_id'], 'usage_date' => $date]);
                $daily->fill([
                    'upload_bytes' => $this->add($daily->upload_bytes ?? 0, $upload),
                    'download_bytes' => $this->add($daily->download_bytes ?? 0, $download),
                ])->save();
                $entries[] = [...$entry, 'assignment_id' => $assignment->id, 'reset_operation_id' => $resets[$assignment->id] ?? null];
            }

            return NodeTrafficBatch::create([
                'node_id' => $node->id, 'batch_id' => $report['batch_id'], 'payload_hash' => $hash,
                'sampled_from' => $report['sampled_from'], 'sampled_to' => $report['sampled_to'],
                'received_at' => $received, 'usage_date' => $date, 'business_timezone' => $setting->business_timezone, 'entries' => $entries,
                'traffic_multiplier' => (string) $multiplier,
            ]);
        }, 5);
    }

    private function scale(int $bytes, BigDecimal $multiplier): int
    {
        $scaled = $multiplier->multipliedBy($bytes)->toScale(0, RoundingMode::HalfUp);
        abort_if($scaled->isGreaterThan(PHP_INT_MAX), 422);

        return $scaled->toInt();
    }

    private function add(int $existing, int $delta): int
    {
        abort_if($existing < 0 || $delta < 0 || $delta > PHP_INT_MAX - $existing, 422);

        return $existing + $delta;
    }
}
