<?php

namespace Tests\Feature;

use App\Models\AccessGroup;
use App\Models\Announcement;
use App\Models\MemberAssignment;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\Vps;
use App\Models\User;
use App\Models\UserOperation;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class OperationHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_business_operations_are_queried_together_and_can_be_filtered(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $this->post('/access-groups', ['name' => '审计访问组'])->assertRedirect();
        $this->post('/plans', ['name' => '审计模板', 'quota_unlimited' => false, 'quota_gib' => 20, 'reset_mode' => 'monthly_first_day'])->assertRedirect();
        $this->post('/members', ['username' => 'history_member', 'name' => '查询成员', 'password' => 'history-password-123', 'password_confirmation' => 'history-password-123'])->assertRedirect();
        $member = User::where('username', 'history_member')->sole();
        $this->put(route('members.assignment.update', $member), ['plan_id' => Plan::sole()->id, 'quota_unlimited' => false, 'quota_gib' => 10, 'reset_mode' => 'monthly_first_day', 'business_timezone' => 'Asia/Singapore'])->assertRedirect();
        $assignment = MemberAssignment::sole();
        $assignment->forceFill(['upload_bytes' => 13, 'download_bytes' => 27])->save();
        $this->post(route('members.assignment.usage.reset', $member), ['confirm_reset' => 1])->assertRedirect();
        $vps = Vps::forceCreate(['name' => '审计 VPS', 'public_address' => 'node.example.com']);
        $this->post(route('nodes.store', $vps), ['name' => '审计节点', 'protocol' => 'vless', 'port' => 443, 'server_name' => 'www.apple.com', 'handshake_address' => 'www.apple.com', 'handshake_port' => 443, 'sort_order' => 0])->assertRedirect();
        $this->put('/settings/reset', ['default_reset_mode' => 'yearly_first_day', 'business_timezone' => 'Asia/Singapore'])->assertRedirect();
        $this->post('/announcements', ['title' => '审计公告', 'body' => 'audit-private-body'])->assertRedirect();
        $this->patch(route('announcements.publication', Announcement::sole()), ['is_published' => true])->assertRedirect();
        $this->patch(route('announcements.publication', Announcement::sole()), ['is_published' => false])->assertRedirect();

        $this->get('/operations')->assertOk()->assertSee('审计节点')->assertSee('审计模板')->assertSee('审计访问组')
            ->assertSee('<thead><tr><th scope="col">时间</th><th scope="col">对象</th><th scope="col">操作</th><th scope="col">操作者</th><th scope="col">变更</th></tr></thead>', false)
            ->assertSee('首次分配')->assertSee('手动重置用量')->assertSee('撤回')->assertDontSee('audit-private-body')
            ->assertViewHas('records', fn ($records) => $records->total() === 11 && $records->pluck('type')->unique()->count() === 8);
        $this->get('/operations?type=assignment&object_id='.$assignment->id.'&action=usage_reset')->assertOk()
            ->assertViewHas('records', fn ($records) => $records->total() === 1 && $records[0]->changes['上传（字节）'] === ['13', '0'] && $records[0]->changes['下载（字节）'] === ['27', '0']);
        $this->get('/operations?type=group&object_id='.AccessGroup::sole()->id)->assertOk()
            ->assertViewHas('records', fn ($records) => $records->total() === 1 && $records[0]->type === 'group');
        $this->get('/operations?type=plan')->assertOk()
            ->assertViewHas('records', fn ($records) => $records[0]->changes['额度（GiB；空值为不限）'] === ['未设置', '20']);
        $this->get('/operations?type=node&object_id=99999')->assertOk()->assertSee('当前条件下没有操作记录。');
    }

    public function test_date_filter_uses_business_days_with_dst_and_includes_the_entire_end_day(): void
    {
        SiteResetSetting::findOrFail(1)->update(['business_timezone' => 'America/New_York']);
        $member = User::factory()->create();
        foreach (['2026-03-08 04:59:59', '2026-03-08 05:00:00', '2026-03-09 03:59:59', '2026-03-09 04:00:00'] as $time) {
            $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
            UserOperation::record($member, null, 'admin_recovered', null);
            DB::table('scheduled_task_failures')->insert(['task' => 'usage:reset-due', 'created_at' => now()]);
        }
        $this->signIn(User::factory()->admin()->create());
        $this->get('/operations?start=2026-03-08&end=2026-03-08')->assertOk()->assertSee('America/New_York')
            ->assertViewHas('records', fn ($records) => $records->pluck('id')->all() === [3, 2]);
        $this->get('/operations/failures?type=schedule&start=2026-03-08&end=2026-03-08')->assertOk()
            ->assertViewHas('records', fn ($records) => $records->pluck('id')->all() === [3, 2]);
    }

    public function test_pagination_is_deterministic_and_preserves_filters(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-19T12:00:00Z'));
        $member = User::factory()->create();
        for ($i = 0; $i < 16; $i++) {
            UserOperation::record($member, null, 'password_reset', null);
        }
        $this->signIn(User::factory()->admin()->create());
        $url = '/operations?type=account&object_id='.$member->id.'&action=password_reset&start=2026-10-19&end=2026-10-19';
        $first = $this->get($url)->assertOk()->assertSee('下一页')->assertViewHas('records', fn ($rows) => $rows->total() === 16 && $rows->first()->id === 16);
        $this->assertStringContainsString('action=password_reset', $first->viewData('records')->nextPageUrl());
        $this->get($url.'&page=2')->assertOk()->assertSee('上一页')->assertViewHas('records', fn ($rows) => $rows->count() === 1 && $rows[0]->id === 1);
    }

    public function test_secrets_in_extra_snapshot_keys_and_job_data_never_reach_the_view(): void
    {
        $member = User::factory()->create();
        UserOperation::create(['user_id' => $member->id, 'action' => 'created', 'values_after' => [
            'is_active' => true, 'password' => 'snapshot-secret-password', 'api_key' => 'snapshot-secret-api-key',
            'subscription_token' => 'snapshot-secret-token', 'unknown' => ['nested' => 'snapshot-secret-nested'],
        ]]);
        DB::table('failed_jobs')->insert(['uuid' => 'sensitive-uuid', 'connection' => 'sensitive-connection', 'queue' => 'sensitive-queue', 'payload' => '{"password":"job-payload-secret"}', 'exception' => 'RuntimeException: job-exception-secret', 'failed_at' => now()]);
        $this->signIn(User::factory()->admin()->create());
        $audit = $this->get('/operations')->assertOk();
        $this->assertSame(['启用' => ['未设置', 'true']], $audit->viewData('records')[0]->changes);
        $this->assertObjectNotHasProperty('values_after', $audit->viewData('records')[0]);
        $failure = $this->get('/operations/failures')->assertOk()->assertSee('队列执行失败');
        $this->assertSame(['id', 'created_at', 'type', 'task'], array_keys((array) $failure->viewData('records')[0]));
        foreach (['snapshot-secret', 'sensitive-', 'job-payload-secret', 'job-exception-secret'] as $secret) {
            $audit->assertDontSee($secret);
            $failure->assertDontSee($secret);
        }
        app('queue.failer')->forget('sensitive-uuid');
        $this->get('/operations/failures')->assertOk()->assertSee('当前条件下没有任务失败记录')
            ->assertViewHas('records', fn ($records) => $records->total() === 0);
    }

    public function test_failed_schedule_events_store_only_known_task_names_and_times(): void
    {
        foreach (['usage:reset-due', 'horizon:snapshot', 'telegram:daily-report', 'unknown-command-with-secret'] as $name) {
            $task = new ScheduledEvent(app(CacheEventMutex::class), 'secret-bearing-command');
            $task->name($name);
            Event::dispatch(new ScheduledTaskFailed($task, new RuntimeException('exception-secret')));
        }
        $this->assertDatabaseCount('scheduled_task_failures', 3);
        $this->assertSame(['usage:reset-due', 'horizon:snapshot', 'telegram:daily-report'], DB::table('scheduled_task_failures')->orderBy('id')->pluck('task')->all());
        $this->assertStringNotContainsString('secret', DB::table('scheduled_task_failures')->get()->toJson());
        $this->signIn(User::factory()->admin()->create());
        $this->get('/operations/failures?type=schedule')->assertOk()->assertSee('自动周期重置')->assertSee('Horizon 指标快照')->assertSee('Telegram 每日用量')
            ->assertViewHas('records', fn ($records) => $records->total() === 3);
        $this->get('/operations/failures?type=queue')->assertOk()->assertSee('当前条件下没有任务失败记录');
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_return_feedback_without_showing_default_results(string $path, array $filters, string $field): void
    {
        $this->signIn(User::factory()->admin()->create());
        $this->get($path.'?'.http_build_query($filters))->assertRedirect(route($path === '/operations' ? 'operations.index' : 'operations.failures'));
        $this->get($path)->assertOk()->assertViewHas('errors', fn ($errors) => $errors->has($field))->assertDontSee('查询结果');
    }

    public static function invalidFilters(): array
    {
        return [
            'type' => ['/operations', ['type' => 'user_operations;drop table users'], 'type'],
            'array' => ['/operations', ['type' => ['account']], 'type'],
            'object' => ['/operations', ['type' => 'account', 'object_id' => -1], 'object_id'],
            'missing type' => ['/operations', ['object_id' => 1], 'type'],
            'action' => ['/operations', ['action' => 'invalid'], 'action'],
            'invalid date' => ['/operations', ['start' => '2026-02-30', 'end' => '2026-03-01'], 'start'],
            'reverse dates' => ['/operations', ['start' => '2026-10-20', 'end' => '2026-10-19'], 'end'],
            'missing end' => ['/operations', ['start' => '2026-10-19'], 'end'],
            'page' => ['/operations', ['page' => 0], 'page'],
            'failure type' => ['/operations/failures', ['type' => 'account'], 'type'],
            'failure action' => ['/operations/failures', ['action' => 'created'], 'action'],
        ];
    }

    public function test_queries_are_admin_only_and_read_only_with_no_web_mutation_routes(): void
    {
        foreach (['/operations', '/operations/failures'] as $path) {
            $this->get($path)->assertRedirect(route('login'));
            $this->signIn(User::factory()->create());
            $this->get($path)->assertForbidden();
            $this->signIn(User::factory()->admin()->create(['is_active' => false]));
            $this->get($path)->assertRedirect(route('login'));
            $this->signIn(User::factory()->admin()->create(['must_change_password' => true]));
            $this->get($path)->assertOk();
            auth()->logout();
        }
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        UserOperation::record($admin, null, 'admin_created', null);
        $before = DB::table('user_operations')->get()->toJson();
        foreach (['/operations', '/operations/failures'] as $path) {
            $this->get($path)->assertOk();
            $this->head($path)->assertOk();
            $this->post($path)->assertStatus(405);
            $this->delete($path)->assertStatus(405);
        }
        $this->assertSame($before, DB::table('user_operations')->get()->toJson());
        $this->assertDatabaseCount('scheduled_task_failures', 0);
        $this->withSession(['auth_version' => $admin->auth_version - 1])->get('/operations')->assertRedirect(route('login'));
    }
}
