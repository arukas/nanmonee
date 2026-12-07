<?php

namespace Tests\Feature;

use App\Models\AdminMcpToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Jobs\RetryFailedJob;
use Mockery;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpHorizonTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true]);
    }

    public function test_horizon_reads_reuse_gate_and_return_only_safe_job_fields(): void
    {
        $job = $this->job('731');
        $repo = Mockery::mock(JobRepository::class);
        $repo->shouldReceive('getFailed')->with(null)->once()->andReturn(collect([$job]));
        $repo->shouldReceive('countFailed')->once()->andReturn(1);
        $repo->shouldReceive('getJobs')->with(['731'])->once()->andReturn(collect([$job]));
        $this->app->instance(JobRepository::class, $repo);
        [$token] = $this->issueMcpToken(User::factory()->admin()->create());
        $this->mcpTool($token, 'horizon_jobs_list', ['status' => 'failed'])->assertOk()
            ->assertJsonPath('result.structuredContent.rows.0.id', '731')
            ->assertJsonPath('result.structuredContent.rows.0.error_code', 'job_failed')
            ->assertDontSee('private-job-content');
        $this->mcpTool($token, 'horizon_job_get', ['job_id' => '731'])->assertOk()
            ->assertJsonPath('result.structuredContent.retry_requested', false)->assertDontSee('private-job-content');

        Gate::define('viewHorizon', fn () => false);
        $this->mcpTool($token, 'horizon_job_get', ['job_id' => '731'])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'forbidden');
    }

    public function test_web_single_retry_and_mcp_batch_retry_claim_each_original_job_only_once(): void
    {
        $first = $this->job('701');
        $second = $this->job('702');
        $repo = Mockery::mock(JobRepository::class);
        $repo->shouldReceive('findFailed')->with('701')->andReturn($first);
        $repo->shouldReceive('findFailed')->with('702')->andReturn($second);
        $repo->shouldReceive('getJobs')->with(['701', '702'])->andReturn(collect([$first, $second]));
        $this->app->instance(JobRepository::class, $repo);
        Bus::fake([RetryFailedJob::class]);

        $batch = (string) Str::uuid();
        DB::table('job_batches')->insert([
            'id' => $batch, 'name' => '隔离批次', 'total_jobs' => 2, 'pending_jobs' => 2,
            'failed_jobs' => 2, 'failed_job_ids' => '["701","702"]', 'options' => serialize([]), 'created_at' => now()->timestamp,
        ]);
        $admin = User::factory()->admin()->create();
        [$manage] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        [$ops] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE, AdminMcpToken::OPERATIONS]);
        $this->mcpTool($manage, 'horizon_job_retry', ['job_id' => '701', 'idempotency_key' => 'deny'])->assertBadRequest();
        $this->post(route('horizon.retry-jobs.show', '701'))->assertSuccessful();
        $this->mcpTool($ops, 'horizon_batches_list')->assertOk()
            ->assertJsonPath('result.structuredContent.rows.0.id', $batch);
        $this->mcpTool($ops, 'horizon_batch_get', ['batch_id' => $batch])->assertOk()
            ->assertJsonPath('result.structuredContent.failed_jobs.0.id', '701')->assertDontSee('private-job-content');

        $args = ['batch_id' => $batch, 'idempotency_key' => 'batch'];
        $requested = $this->mcpTool($ops, 'horizon_batch_retry', $args)->assertOk()
            ->assertJsonPath('result.structuredContent.accepted_count', 1)
            ->assertJsonPath('result.structuredContent.skipped_count', 1);
        $this->mcpTool($ops, 'horizon_batch_retry', $args)->assertOk()
            ->assertJsonPath('result.structuredContent.call_id', $requested->json('result.structuredContent.call_id'));
        $this->mcpTool($ops, 'horizon_job_retry', ['job_id' => '702', 'idempotency_key' => 'another-key'])->assertOk()
            ->assertJsonPath('result.structuredContent.accepted', false);
        $this->post(route('horizon.jobs-batches.retry', $batch))->assertSuccessful();
        $this->assertDatabaseCount('admin_horizon_retry_requests', 2);
        Bus::assertDispatchedTimes(RetryFailedJob::class, 2);
    }

    private function job(string $id): object
    {
        return (object) [
            'id' => $id, 'status' => 'failed', 'index' => 0,
            'payload' => '{"private":"private-job-content"}', 'exception' => 'private-job-content',
            'failed_at' => now()->timestamp, 'retried_by' => '[]',
        ];
    }
}
