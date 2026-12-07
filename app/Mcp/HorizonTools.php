<?php

namespace App\Mcp;

use App\Models\AdminMcpToken;
use App\Services\HorizonRetries;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\TagRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\Http\Controllers\BatchesController;
use Laravel\Horizon\Http\Controllers\DashboardStatsController;
use Laravel\Horizon\Http\Controllers\JobMetricsController;
use Laravel\Horizon\Http\Controllers\MasterSupervisorController;
use Laravel\Horizon\Http\Controllers\MonitoringController;
use Laravel\Horizon\Http\Controllers\QueueMetricsController;
use Laravel\Horizon\Http\Controllers\WorkloadController;
use Laravel\Horizon\Jobs\MonitorTag;
use Laravel\Horizon\Jobs\StopMonitoringTag;
use Laravel\Mcp\Request;

class HorizonTools
{
    private const JOB_LISTS = [
        'pending' => ['getPending', 'countPending'],
        'completed' => ['getCompleted', 'countCompleted'],
        'silenced' => ['getSilenced', 'countSilenced'],
        'failed' => ['getFailed', 'countFailed'],
    ];

    public function __construct(
        private JobRepository $jobs,
        private TagRepository $tags,
        private BatchRepository $batches,
        private HorizonRetries $retries,
    ) {
    }

    public function tools(): array
    {
        $manage = [AdminMcpToken::MANAGE];
        $ops = [AdminMcpToken::MANAGE, AdminMcpToken::OPERATIONS];
        $job = fn (JsonSchema $schema): array => ['job_id' => $schema->string()->max(36)->required()];
        $batch = fn (JsonSchema $schema): array => ['batch_id' => $schema->string()->format('uuid')->required()];
        $tag = fn (JsonSchema $schema): array => ['tag' => $schema->string()->max(128)->required()];
        $metric = fn (JsonSchema $schema): array => ['kind' => $schema->string()->enum(['job', 'queue'])->required()];

        return [
            $this->tool('horizon_stats_get', '查看 Horizon 总体状态、处理速率、失败数与队列等待。', fn (): array => [
                'stats' => app(DashboardStatsController::class)->index(),
            ]),
            $this->tool('horizon_workload_list', '查看队列工作负载、等待秒数和进程数。', $this->workload(...)),
            $this->tool('horizon_supervisors_list', '查看 Horizon master 和 supervisor 的状态与进程数。', $this->supervisors(...)),
            $this->tool('horizon_metrics_list', '列出采集到指标的 job 或队列。', $this->metricList(...), $metric),
            $this->tool(
                'horizon_metrics_get',
                '查看指定 job 或队列的耗时及吞吐序列。',
                $this->metricGet(...),
                fn (JsonSchema $schema): array => [...$metric($schema), 'metric_id' => $schema->string()->max(255)->required()]
            ),
            $this->tool('horizon_tags_list', '查看监控标签及关联任务数量。', fn (): array => [
                'rows' => app(MonitoringController::class)->index()->all(),
            ]),
            $this->tool('horizon_tag_add', '开始监控指定标签。', $this->addTag(...), $tag, $manage, external: true),
            $this->tool('horizon_tag_remove', '停止监控指定标签。', $this->removeTag(...), $tag, $manage, external: true),
            $this->tool(
                'horizon_tag_jobs_list',
                '按监控标签分页查看任务的安全摘要。',
                $this->tagJobs(...),
                fn (JsonSchema $schema): array => [...$tag($schema), 'offset' => $schema->integer()->min(0)]
            ),
            $this->tool(
                'horizon_jobs_list',
                '查询待处理、完成、静默或失败任务的安全摘要。',
                $this->jobList(...),
                fn (JsonSchema $schema): array => [
                    'status' => $schema->string()->enum(array_keys(self::JOB_LISTS))->required(),
                    'after_index' => $schema->integer()->min(0),
                ]
            ),
            $this->tool('horizon_job_get', '按 ID 查询任务的状态、时间和重试次数。', $this->jobGet(...), $job, target: 'job_id'),
            $this->tool(
                'horizon_batches_list',
                '分页查询批次并支持按名称或 ID 搜索。',
                $this->batchList(...),
                fn (JsonSchema $schema): array => ['q' => $schema->string()->max(100), 'before_id' => $schema->string()->format('uuid')]
            ),
            $this->tool(
                'horizon_batch_get',
                '按批次 ID 查询状态、任务计数和失败任务摘要。',
                $this->batchGet(...),
                fn (JsonSchema $schema): array => [...$batch($schema), 'offset' => $schema->integer()->min(0)],
                target: 'batch_id'
            ),
            $this->tool(
                'horizon_job_retry',
                '重试指定失败任务。每个原任务 ID 只受理一次。',
                $this->retryJob(...),
                $job,
                $ops,
                'job_id',
                external: true
            ),
            $this->tool(
                'horizon_batch_retry',
                '重试指定批次里尚未重新提交的原失败任务。',
                $this->retryBatch(...),
                $batch,
                $ops,
                'batch_id',
                external: true
            ),
        ];
    }

    private function tool(string $name, string $description, \Closure $action, ?\Closure $input = null, array $scopes = [], ?string $target = null, bool $external = false): AdminTool
    {
        return new AdminTool(
            $name,
            $description,
            $action,
            $input,
            $scopes,
            $target,
            authorize: fn () => Gate::authorize('viewHorizon'),
            external: $external
        );
    }

    private function workload(): array
    {
        $rows = app(WorkloadController::class)->index(app(WorkloadRepository::class));

        return ['rows' => array_map(fn (array $row): array => Arr::only($row, ['name', 'length', 'wait', 'processes', 'split_queues']), $rows)];
    }

    private function supervisors(): array
    {
        $masters = app(MasterSupervisorController::class)->index(app(MasterSupervisorRepository::class), app(SupervisorRepository::class));

        return ['rows' => $masters->map(fn (object $master): array => [
            'name' => $master->name, 'status' => $master->status,
            'supervisors' => $master->supervisors->map(fn (object $supervisor): array => [
                'name' => $supervisor->name, 'status' => $supervisor->status,
                'processes' => collect($supervisor->processes)->sum(),
            ])->all(),
        ])->values()->all()];
    }

    private function metrics(Request $request): JobMetricsController|QueueMetricsController
    {
        $data = $request->validate(['kind' => ['required', Rule::in(['job', 'queue'])]]);

        return $data['kind'] === 'job' ? app(JobMetricsController::class) : app(QueueMetricsController::class);
    }

    private function metricList(Request $request): array
    {
        return ['ids' => array_values($this->metrics($request)->index())];
    }

    private function metricGet(Request $request): array
    {
        $data = $request->validate(['metric_id' => ['required', 'string', 'max:255']]);

        return ['rows' => $this->metrics($request)->show($data['metric_id'])->map(fn (object $row): array => [
            'time' => $row->time,
            'runtime_seconds' => $row->runtime,
            'throughput' => $row->throughput,
            'wait_seconds' => $row->wait ?? null,
        ])->values()->all()];
    }

    private function tag(Request $request): string
    {
        return $request->validate(['tag' => ['required', 'string', 'max:128']])['tag'];
    }

    private function addTag(Request $request): array
    {
        $tag = $this->tag($request);
        dispatch(new MonitorTag($tag));

        return ['monitoring' => true];
    }

    private function removeTag(Request $request): array
    {
        $tag = $this->tag($request);
        dispatch(new StopMonitoringTag($tag));

        return ['monitoring' => false];
    }

    private function tagJobs(Request $request): array
    {
        $tag = $this->tag($request);
        $offset = $this->offset($request);
        $ids = $this->tags->paginate($tag, $offset, 25);
        $total = $this->tags->count($tag);

        return [
            'rows' => $this->jobs->getJobs($ids, $offset)->map($this->job(...))->values()->all(),
            'total' => $total,
            'next_offset' => $offset + 25 < $total ? $offset + 25 : null,
        ];
    }

    private function offset(Request $request): int
    {
        return $request->validate(['offset' => ['sometimes', 'integer:strict', 'min:0', 'max:1000000']])['offset'] ?? 0;
    }

    private function jobId(Request $request): string
    {
        $id = $request->validate(['job_id' => ['required', 'string', 'max:36']])['job_id'];
        if (! Str::isUuid($id) && (strlen($id) > 19 || ! ctype_digit($id))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['job_id' => '请输入 Horizon 任务编号。']);
        }

        return $id;
    }

    private function jobList(Request $request): array
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(self::JOB_LISTS))],
            'after_index' => ['sometimes', 'integer:strict', 'min:0', 'max:1000000'],
        ]);
        [$get, $count] = self::JOB_LISTS[$data['status']];
        $rows = $this->jobs->$get($data['after_index'] ?? null);
        $total = $this->jobs->$count();
        $index = $rows->last()?->index;

        return ['rows' => $rows->map($this->job(...))->values()->all(), 'total' => $total,
            'next_after_index' => $index !== null && $index + 1 < $total ? $index : null];
    }

    private function jobGet(Request $request): array
    {
        $id = $this->jobId($request);
        $job = $this->jobs->getJobs([$id])->first();
        abort_if($job === null, 404);

        return [...$this->job($job), 'retry_requested' => DB::table('admin_horizon_retry_requests')->where('job_id', $id)->exists()];
    }

    private function job(object $job): array
    {
        $retries = json_decode(($job->retried_by ?? null) ?: '[]', true);

        return [
            'id' => (string) $job->id,
            'status' => $job->status,
            'reserved_at' => $this->time($job->reserved_at ?? null),
            'completed_at' => $this->time($job->completed_at ?? null),
            'failed_at' => $this->time($job->failed_at ?? null),
            'error_code' => $job->status === 'failed' ? 'job_failed' : null,
            'retry_count' => is_array($retries) ? count($retries) : 0,
        ];
    }

    private function time(mixed $value): ?string
    {
        return is_numeric($value) ? CarbonImmutable::createFromTimestampUTC((float) $value)->toIso8601String() : null;
    }

    private function batchId(Request $request): string
    {
        return $request->validate(['batch_id' => ['required', 'uuid']])['batch_id'];
    }

    private function batchList(Request $request): array
    {
        $data = $request->validate(['q' => ['sometimes', 'string', 'max:100'], 'before_id' => ['sometimes', 'uuid']]);
        $query = ['query' => $data['q'] ?? null, 'before_id' => $data['before_id'] ?? null];
        $rows = app(BatchesController::class)->index(HttpRequest::create('/', 'GET', $query))['batches'];

        return ['rows' => array_map($this->batch(...), $rows), 'next_before_id' => count($rows) === 50 ? $rows[49]->id : null];
    }

    private function batchGet(Request $request): array
    {
        $batch = $this->batches->find($this->batchId($request));
        abort_if($batch === null, 404);
        $offset = $this->offset($request);
        $failed = $this->jobs->getJobs(array_slice($batch->failedJobIds, $offset, 25));

        return [
            ...$this->batch($batch),
            'failed_jobs' => $failed->map($this->job(...))->values()->all(),
            'next_offset' => $offset + 25 < count($batch->failedJobIds) ? $offset + 25 : null,
        ];
    }

    private function batch(Batch $batch): array
    {
        return [
            'id' => $batch->id, 'total_jobs' => $batch->totalJobs, 'pending_jobs' => $batch->pendingJobs, 'failed_jobs_count' => $batch->failedJobs,
            'created_at' => $batch->createdAt->toIso8601String(), 'cancelled_at' => $batch->cancelledAt?->toIso8601String(),
            'finished_at' => $batch->finishedAt?->toIso8601String(),
        ];
    }

    private function retryJob(Request $request, mixed $subject, string $callId): array
    {
        $id = $this->jobId($request);
        $result = $this->retries->job($request->user(), $id, $callId);
        abort_unless($result['exists'], 404);

        return ['job_id' => $id, 'accepted' => $result['accepted']];
    }

    private function retryBatch(Request $request, mixed $subject, string $callId): array
    {
        $id = $this->batchId($request);
        $result = $this->retries->batch($request->user(), $id, $callId);
        abort_if($result === null, 404);

        return ['batch_id' => $id, ...$result];
    }
}
