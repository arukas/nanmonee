<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\Plan;
use App\Models\PlanOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PlanManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_plan_table_has_mobile_card_labels_and_actions(): void
    {
        $plan = $this->createPlan();
        $this->signIn(User::factory()->admin()->create());

        $response = $this->get('/plans')->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        $this->assertSame(1, $xpath->query('//table[contains(@class, "table-cards")]//th[@scope="row"]//strong[text()="常用共享"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="默认额度"]')->length);
        $this->assertSame(1, $xpath->query('//a[@aria-label="编辑 常用共享" and @href="'.route('plans.edit', $plan).'"]')->length);
    }

    public function test_an_admin_can_create_edit_disable_and_re_enable_a_template_with_operation_records(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $data = $this->planInput();

        $this->get('/plans')->assertOk()->assertSee('还没有套餐模板');
        $this->get('/plans/create')->assertOk()->assertSee('重置方式');
        $this->post('/plans', [...$data, 'is_active' => false, 'quota_bytes' => 1, 'actor_id' => 999])
            ->assertRedirect();

        $plan = Plan::sole();
        $this->assertSame(100, $plan->quota_gib);
        $this->assertSame(ResetMode::MonthlyFirstDay, $plan->reset_mode);
        $this->assertTrue($plan->is_active);
        $this->get('/plans')->assertOk()->assertSee('常用共享')->assertSee('100 GiB')->assertSee('每月 1 日');
        $this->get(route('plans.edit', $plan))->assertOk()->assertSee('value="100"', false);

        $this->put(route('plans.update', $plan), [...$data, 'quota_gib' => '150', 'is_active' => false, 'quota_bytes' => 1])
            ->assertRedirect(route('plans.edit', $plan));
        $this->assertSame(150, $plan->fresh()->quota_gib);
        $this->assertTrue($plan->fresh()->is_active);
        $this->get('/plans')->assertOk()->assertSee('150 GiB');

        $this->patch(route('plans.status', $plan), ['is_active' => '0'])
            ->assertRedirect(route('plans.edit', $plan))->assertSessionHas('status', '套餐模板已停用。');
        $this->assertFalse($plan->fresh()->is_active);
        $this->get('/plans')->assertOk()->assertSee('已停用');
        $this->patch(route('plans.status', $plan), ['is_active' => '1'])->assertRedirect();
        $this->assertTrue($plan->fresh()->is_active);

        $operations = PlanOperation::orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'disabled', 'enabled'], $operations->pluck('action')->all());
        $createdValues = ['name' => '常用共享', 'quota_gib' => 100, 'five_hour_quota_gib' => null, 'reset_mode' => 'monthly_first_day', 'is_active' => true, 'access_group_ids' => []];
        $updatedValues = [...$createdValues, 'quota_gib' => 150];
        $this->assertNull($operations[0]->values_before);
        $this->assertSame($createdValues, $operations[0]->values_after);
        $this->assertSame($createdValues, $operations[1]->values_before);
        $this->assertSame($updatedValues, $operations[1]->values_after);
        $this->assertSame($updatedValues, $operations[2]->values_before);
        $this->assertSame([...$updatedValues, 'is_active' => false], $operations[2]->values_after);
        $this->assertSame($operations[2]->values_after, $operations[3]->values_before);
        $this->assertSame($updatedValues, $operations[3]->values_after);

        foreach ($operations as $operation) {
            $this->assertSame($admin->id, $operation->actor->id);
            $this->assertSame($plan->id, $operation->plan->id);
            $this->assertTrue($operation->created_at->equalTo(now()));
        }
    }

    #[DataProvider('resetModes')]
    public function test_traditional_reset_modes_allow_zero_quota(string $mode): void
    {
        $this->signIn(User::factory()->admin()->create());
        $this->post('/plans', [...$this->planInput(), 'reset_mode' => $mode, 'quota_gib' => '1'])->assertRedirect();
        $plan = Plan::sole();
        $this->assertSame($mode, $plan->reset_mode->value);
        $this->assertSame(1, $plan->quota_gib);

        $this->put(route('plans.update', $plan), [...$this->planInput(), 'name' => '零额度模板', 'reset_mode' => $mode, 'quota_gib' => '0'])
            ->assertRedirect();
        $this->assertSame('零额度模板', $plan->fresh()->name);
        $this->assertSame($mode, $plan->fresh()->reset_mode->value);
        $this->assertSame(0, $plan->fresh()->quota_gib);
        $this->get('/plans')->assertOk()->assertSee('0 GiB')->assertSee(ResetMode::from($mode)->label());
    }

    public static function resetModes(): array
    {
        return array_map(fn (ResetMode $mode) => [$mode->value], array_filter(ResetMode::cases(), fn (ResetMode $mode) => $mode !== ResetMode::WeeklyMonday));
    }

    public function test_weekly_form_switches_without_javascript_and_audits_limit_changes(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $this->get('/plans/create')->assertOk()->assertSee('传统套餐')->assertSee('周期限额')
            ->assertSee('name="traditional_unlimited"', false)->assertSee('name="five_hour_quota_gib"', false);
        $input = ['name' => '自然周', 'reset_mode' => 'weekly_monday', 'traditional_unlimited' => '1', 'quota_gib' => '2', 'five_hour_quota_gib' => '4'];
        $this->post('/plans', $input)->assertSessionHasNoErrors();
        $plan = Plan::sole();
        $this->assertSame(2, $plan->quota_gib);
        $this->assertSame(4, $plan->five_hour_quota_gib);
        $this->get(route('plans.edit', $plan))->assertOk()->assertSee('value="weekly_monday" selected', false);
        $this->get('/plans')->assertSee('每周 2 GiB')->assertSee('5 小时 4 GiB');
        $this->put(route('plans.update', $plan), [...$input, 'reset_mode' => 'never'])->assertSessionHasNoErrors();
        $this->assertNull($plan->refresh()->quota_gib);
        $this->assertNull($plan->five_hour_quota_gib);
        $operation = PlanOperation::where('action', 'updated')->sole();
        $this->assertSame(4, $operation->values_before['five_hour_quota_gib']);
        $this->assertNull($operation->values_after['five_hour_quota_gib']);
        $this->get('/operations?type=plan')->assertOk()->assertSee('5 小时额度（GiB）');
    }

    public function test_weekly_plan_changes_preserve_traffic_and_clear_only_changed_windows(): void
    {
        $this->travelTo(now()->parse('2026-12-09 04:00:00 UTC'));
        $this->signIn(User::factory()->admin()->create());
        $plan = $this->createPlan();
        $assignment = $plan->assignments()->create(['user_id' => User::factory()->create()->id, 'assigned_at' => now()]);
        $window = ['five_hour_started_at' => now(), 'five_hour_used_bytes' => 77];
        $assignment->forceFill([...$window, 'upload_bytes' => 80, 'download_bytes' => 120])->save();
        $url = route('plans.update', $plan);
        $weekly = [...$this->planInput(), 'reset_mode' => 'weekly_monday'];
        $this->put($url, $weekly)->assertSessionHasNoErrors();
        $this->assertNull($assignment->refresh()->five_hour_started_at);
        $this->assertSame(0, $assignment->five_hour_used_bytes);
        $this->assertSame('2026-12-13 16:00:00', $assignment->next_reset_at->utc()->toDateTimeString());

        $assignment->forceFill($window)->save();
        $this->put($url, [...$weekly, 'five_hour_quota_gib' => 2])->assertSessionHasNoErrors();
        $this->assertNull($assignment->refresh()->five_hour_started_at);
        $this->assertSame(0, $assignment->five_hour_used_bytes);
        $assignment->forceFill($window)->save();
        $this->put($url, [...$weekly, 'quota_gib' => 5, 'five_hour_quota_gib' => 7])->assertSessionHasNoErrors();
        $this->assertSame(77, $assignment->refresh()->five_hour_used_bytes);
        $this->assertTrue($assignment->five_hour_started_at->equalTo(now()));
        $this->put($url, [...$weekly, 'five_hour_quota_gib' => null])->assertSessionHasNoErrors();
        $this->assertNull($assignment->refresh()->five_hour_started_at);
        $this->assertSame(0, $assignment->five_hour_used_bytes);

        $assignment->forceFill($window)->save();
        $this->put($url, [...$this->planInput(), 'reset_mode' => 'never'])->assertSessionHasNoErrors();
        $this->assertNull($assignment->refresh()->next_reset_at);
        $this->assertNull($assignment->five_hour_started_at);
        $this->assertSame(0, $assignment->five_hour_used_bytes);
        $this->assertSame(80, $assignment->upload_bytes);
        $this->assertSame(120, $assignment->download_bytes);
    }

    #[DataProvider('invalidWeeklyInputs')]
    public function test_invalid_weekly_limits_are_rejected_on_create_and_edit(string $field, mixed $value): void
    {
        $this->signIn(User::factory()->admin()->create());
        $plan = $this->createPlan();
        $input = [...$this->planInput(), 'reset_mode' => 'weekly_monday', $field => $value];
        $this->post('/plans', $input)->assertSessionHasErrors($field);
        $this->put(route('plans.update', $plan), $input)->assertSessionHasErrors($field);
        $this->assertDatabaseCount('plan_operations', 0);
    }

    public static function invalidWeeklyInputs(): array
    {
        return [
            ['quota_unlimited', true], ['quota_gib', null], ['quota_gib', 0], ['quota_gib', '1.5'],
            ['quota_gib', true], ['five_hour_quota_gib', true],
            ['five_hour_quota_gib', 0], ['five_hour_quota_gib', -1], ['five_hour_quota_gib', '1.5'], ['five_hour_quota_gib', 2147483648],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_create_and_edit_inputs_do_not_change_data_or_write_records(string $field, mixed $value): void
    {
        $plan = $this->createPlan();
        $this->signIn(User::factory()->admin()->create());
        $data = [...$this->planInput(), $field => $value];

        $this->post('/plans', $data)->assertSessionHasErrors($field);
        $this->put(route('plans.update', $plan), $data)->assertSessionHasErrors($field);

        $this->assertDatabaseCount('plans', 1);
        $this->assertDatabaseCount('plan_operations', 0);
        $this->assertSame('常用共享', $plan->fresh()->name);
        $this->assertSame(100, $plan->fresh()->quota_gib);
        $this->assertSame(ResetMode::MonthlyFirstDay, $plan->fresh()->reset_mode);
    }

    public static function invalidInputs(): array
    {
        return [
            'missing name' => ['name', ''],
            'long name' => ['name', str_repeat('名', 101)],
            'array name' => ['name', ['template']],
            'missing quota' => ['quota_gib', null],
            'negative quota' => ['quota_gib', '-1'],
            'integer overflow' => ['quota_gib', '8589934592'],
            '32-bit GiB limit' => ['quota_gib', '2147483648'],
            'fraction above limit' => ['quota_gib', '2147483647.001'],
            'huge quota' => ['quota_gib', '99999999999999999999'],
            'scientific notation' => ['quota_gib', '1e3'],
            'fractional quota' => ['quota_gib', '0.1'],
            'not a number' => ['quota_gib', 'unlimited'],
            'array quota' => ['quota_gib', ['100']],
            'missing unlimited choice' => ['quota_unlimited', null],
            'invalid unlimited choice' => ['quota_unlimited', 'unlimited'],
            'missing mode' => ['reset_mode', null],
            'unknown mode' => ['reset_mode', 'monthly'],
            'array mode' => ['reset_mode', ['never']],
        ];
    }

    #[DataProvider('invalidStatuses')]
    public function test_invalid_status_is_rejected_without_changing_the_template(mixed $status): void
    {
        $plan = $this->createPlan();
        $this->signIn(User::factory()->admin()->create());

        $this->patch(route('plans.status', $plan), ['is_active' => $status])->assertSessionHasErrors('is_active');

        $this->assertTrue($plan->fresh()->is_active);
        $this->assertDatabaseCount('plan_operations', 0);
    }

    public static function invalidStatuses(): array
    {
        return [[null], ['active'], [2], [[]]];
    }

    public function test_unlimited_quota_is_explicit_and_can_be_changed_to_and_from_a_limited_quota(): void
    {
        $this->signIn(User::factory()->admin()->create());

        $this->post('/plans', [...$this->planInput(), 'quota_unlimited' => '1', 'quota_gib' => 'ignored'])
            ->assertRedirect();
        $plan = Plan::sole();
        $this->assertNull($plan->quota_gib);
        $this->assertNull(PlanOperation::sole()->values_after['quota_gib']);
        $this->get('/plans')->assertOk()->assertSee('不限流量');
        $this->get(route('plans.edit', $plan))->assertOk();

        $this->put(route('plans.update', $plan), [...$this->planInput(), 'quota_gib' => '0'])->assertRedirect();
        $this->assertSame(0, $plan->fresh()->quota_gib);
        $this->get('/plans')->assertOk()->assertSee('0 GiB');
        $operation = PlanOperation::latest('id')->firstOrFail();
        $this->assertNull($operation->values_before['quota_gib']);
        $this->assertSame(0, $operation->values_after['quota_gib']);

        $this->put(route('plans.update', $plan), [
            'name' => '不限流量模板',
            'quota_unlimited' => true,
            'reset_mode' => 'never',
        ])->assertRedirect();
        $this->assertNull($plan->fresh()->quota_gib);
        $operation = PlanOperation::latest('id')->firstOrFail();
        $this->assertSame(0, $operation->values_before['quota_gib']);
        $this->assertNull($operation->values_after['quota_gib']);
    }

    public function test_the_maximum_finite_quota_is_saved_as_integer_gib(): void
    {
        $this->signIn(User::factory()->admin()->create());

        $this->post('/plans', [...$this->planInput(), 'quota_gib' => '2147483647'])->assertRedirect();

        $this->assertSame(2_147_483_647, Plan::sole()->quota_gib);
        $this->get('/plans')->assertOk()->assertSee('2147483647 GiB');
    }

    #[DataProvider('unauthorizedActors')]
    public function test_guests_and_members_cannot_access_any_template_management_route(bool $isMember): void
    {
        $plan = $this->createPlan();

        if ($isMember) {
            $this->signIn(User::factory()->create());
            $this->get('/account')->assertOk()->assertDontSee(route('plans.index'));
        }

        foreach ([
            ['get', '/plans', []],
            ['get', '/plans/create', []],
            ['get', route('plans.edit', $plan), []],
            ['post', '/plans', $this->planInput()],
            ['put', route('plans.update', $plan), [...$this->planInput(), 'quota_gib' => '150']],
            ['patch', route('plans.status', $plan), ['is_active' => false]],
        ] as [$method, $url, $data]) {
            $response = $this->{$method}($url, $data);

            if ($isMember) {
                $response->assertForbidden();
            } else {
                $response->assertRedirect(route('login'));
            }
        }

        $this->assertDatabaseCount('plans', 1);
        $this->assertDatabaseCount('plan_operations', 0);
        $this->assertTrue($plan->fresh()->is_active);
        $this->assertSame(100, $plan->fresh()->quota_gib);
    }

    public static function unauthorizedActors(): array
    {
        return ['guest' => [false], 'member' => [true]];
    }

    public function test_saving_identical_values_and_repeating_a_status_request_do_not_add_operation_records(): void
    {
        $plan = $this->createPlan();
        $this->signIn(User::factory()->admin()->create());

        $this->put(route('plans.update', $plan), $this->planInput())->assertRedirect();
        $this->patch(route('plans.status', $plan), ['is_active' => true])->assertRedirect();
        $this->assertDatabaseCount('plan_operations', 0);

        $this->patch(route('plans.status', $plan), ['is_active' => false])->assertRedirect();
        $this->patch(route('plans.status', $plan), ['is_active' => false])->assertRedirect();
        $this->assertDatabaseCount('plan_operations', 1);
    }

    #[DataProvider('mutations')]
    public function test_a_failed_operation_record_rolls_back_the_template_change(string $mutation): void
    {
        $plan = $this->createPlan();
        $this->signIn(User::factory()->admin()->create());
        $this->withoutExceptionHandling();
        PlanOperation::creating(fn () => throw new RuntimeException('Operation record unavailable'));

        try {
            match ($mutation) {
                'create' => $this->post('/plans', $this->planInput()),
                'edit' => $this->put(route('plans.update', $plan), [...$this->planInput(), 'quota_gib' => '150']),
                'status' => $this->patch(route('plans.status', $plan), ['is_active' => false]),
            };
            $this->fail('The operation record failure must not be swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Operation record unavailable', $exception->getMessage());
        } finally {
            PlanOperation::flushEventListeners();
        }

        $this->assertDatabaseCount('plans', 1);
        $this->assertDatabaseCount('plan_operations', 0);
        $this->assertTrue($plan->fresh()->is_active);
        $this->assertSame(100, $plan->fresh()->quota_gib);
    }

    public static function mutations(): array
    {
        return [['create'], ['edit'], ['status']];
    }

    public function test_templates_are_paginated_and_user_supplied_names_are_escaped(): void
    {
        $this->signIn(User::factory()->admin()->create());

        for ($index = 0; $index < 16; $index++) {
            $this->createPlan();
        }

        $this->post('/plans', [...$this->planInput(), 'name' => '<script>alert(1)</script>'])->assertRedirect();
        $this->get('/plans')->assertOk()->assertSee('下一页')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
        $this->get('/plans?page=2')->assertOk()->assertSee('上一页')
            ->assertViewHas('plans', fn ($plans) => $plans->count() === 2);
    }

    private function planInput(): array
    {
        return ['name' => '常用共享', 'quota_unlimited' => '0', 'quota_gib' => '100', 'reset_mode' => 'monthly_first_day'];
    }

    private function createPlan(): Plan
    {
        return Plan::create(['name' => '常用共享', 'quota_gib' => 100, 'reset_mode' => ResetMode::MonthlyFirstDay, 'is_active' => true]);
    }
}
