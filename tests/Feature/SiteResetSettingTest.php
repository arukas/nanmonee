<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\Plan;
use App\Models\PlanOperation;
use App\Models\SiteResetSetting;
use App\Models\SiteResetSettingOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SiteResetSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_can_view_the_initial_defaults_and_only_concrete_modes_are_offered(): void
    {
        $this->signIn(User::factory()->admin()->create());

        $setting = SiteResetSetting::sole();
        $this->assertSame(1, $setting->id);
        $this->assertSame(ResetMode::MonthlyFirstDay, $setting->default_reset_mode);
        $this->assertSame('Asia/Singapore', $setting->business_timezone);
        $this->get('/settings/reset')->assertOk()->assertSee('站点默认重置方式')
            ->assertSee('value="monthly_first_day" selected', false)
            ->assertSee('value="Asia/Singapore" selected', false)
            ->assertDontSee('value="site_default"', false)
            ->assertDontSee('value="weekly_monday"', false);
        $this->assertDatabaseCount('site_reset_setting_operations', 0);
    }

    #[DataProvider('concreteModes')]
    public function test_an_admin_can_save_each_concrete_mode_with_audited_before_and_after_values(string $mode): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $this->put('/settings/reset', [
            'default_reset_mode' => $mode,
            'business_timezone' => 'America/New_York',
            'id' => 2,
            'actor_id' => 999,
            'created_at' => '2000-01-01 00:00:00',
        ])->assertRedirect(route('settings.reset.edit'))->assertSessionHas('status', '站点重置设置已保存。');

        $setting = SiteResetSetting::sole();
        $this->assertSame(1, $setting->id);
        $this->assertSame(ResetMode::from($mode), $setting->default_reset_mode);
        $this->assertSame('America/New_York', $setting->business_timezone);
        $this->assertSame('UTC', config('app.timezone'));
        $operation = SiteResetSettingOperation::sole();
        $this->assertTrue($operation->actor->is($admin));
        $this->assertTrue($operation->setting->is($setting));
        $this->assertSame($this->defaults(), $operation->values_before);
        $this->assertSame(['default_reset_mode' => $mode, 'business_timezone' => 'America/New_York'], $operation->values_after);
        $this->assertTrue($operation->created_at->equalTo(now()));
        $this->get('/settings/reset')->assertOk()->assertSee('value="'.$mode.'" selected', false)
            ->assertSee('value="America/New_York" selected', false);
    }

    public static function concreteModes(): array
    {
        return array_map(fn (ResetMode $mode) => [$mode->value], array_values(array_filter(
            ResetMode::cases(),
            fn (ResetMode $mode) => ! in_array($mode, [ResetMode::SiteDefault, ResetMode::WeeklyMonday], true),
        )));
    }

    #[DataProvider('validTimezones')]
    public function test_utc_and_iana_business_timezones_can_be_saved(string $timezone): void
    {
        $this->signIn(User::factory()->admin()->create());

        $this->put('/settings/reset', [...$this->defaults(), 'business_timezone' => $timezone])->assertRedirect();

        $this->assertSame($timezone, SiteResetSetting::sole()->business_timezone);
        $this->assertSame($timezone, SiteResetSettingOperation::sole()->values_after['business_timezone']);
    }

    public static function validTimezones(): array
    {
        return [['UTC'], ['Asia/Shanghai'], ['Europe/Berlin']];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_settings_do_not_change_data_or_record_an_operation(string $field, mixed $value): void
    {
        $this->signIn(User::factory()->admin()->create());

        $this->followingRedirects()->from('/settings/reset')
            ->put('/settings/reset', [...$this->defaults(), $field => $value])
            ->assertOk()->assertViewIs('settings.reset')
            ->assertViewHas('errors', fn ($errors) => $errors->has($field))
            ->assertSee('请检查填写内容');

        $this->assertDatabaseHas('site_reset_settings', ['id' => 1, ...$this->defaults()]);
        $this->assertDatabaseCount('site_reset_setting_operations', 0);
    }

    public static function invalidInputs(): array
    {
        return [
            'missing mode' => ['default_reset_mode', null],
            'weekly plan only' => ['default_reset_mode', 'weekly_monday'],
            'recursive site default' => ['default_reset_mode', 'site_default'],
            'unknown mode' => ['default_reset_mode', 'monthly'],
            'array mode' => ['default_reset_mode', ['never']],
            'numeric mode' => ['default_reset_mode', 1],
            'missing timezone' => ['business_timezone', null],
            'empty timezone' => ['business_timezone', ''],
            'unknown timezone' => ['business_timezone', 'Not/A_Timezone'],
            'ambiguous abbreviation' => ['business_timezone', 'CST'],
            'fixed offset' => ['business_timezone', '+08:00'],
            'long timezone' => ['business_timezone', str_repeat('A', 65)],
            'array timezone' => ['business_timezone', ['Asia/Singapore']],
            'numeric timezone' => ['business_timezone', 8],
            'boolean timezone' => ['business_timezone', false],
        ];
    }

    #[DataProvider('unauthorizedActors')]
    public function test_only_an_active_admin_can_manage_settings(string $actor): void
    {
        if ($actor !== 'guest') {
            $this->signIn(User::factory()->create([
                'is_admin' => $actor !== 'member',
                'is_active' => $actor !== 'inactive admin',
            ]));
        }

        if ($actor === 'member') {
            $this->get('/account')->assertOk()->assertDontSee(route('settings.reset.edit'));
        }

        foreach (['get', 'put'] as $method) {
            $response = $this->{$method}('/settings/reset', $method === 'put' ? [
                'default_reset_mode' => 'never',
                'business_timezone' => 'UTC',
            ] : []);

            if ($actor === 'member') {
                $response->assertForbidden();
            } else {
                $response->assertRedirect(route('login'));
            }
        }

        $this->assertDatabaseHas('site_reset_settings', ['id' => 1, ...$this->defaults()]);
        $this->assertDatabaseCount('site_reset_setting_operations', 0);
    }

    public static function unauthorizedActors(): array
    {
        return [['guest'], ['member'], ['inactive admin']];
    }

    public function test_repeated_saves_without_changes_do_not_record_an_operation_or_change_the_timestamp(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $updatedAt = SiteResetSetting::sole()->updated_at;
        $this->travel(1)->hour();

        $this->put('/settings/reset', $this->defaults())->assertRedirect();
        $this->put('/settings/reset', $this->defaults())->assertRedirect();

        $this->assertDatabaseCount('site_reset_setting_operations', 0);
        $this->assertTrue($updatedAt->equalTo(SiteResetSetting::sole()->updated_at));
    }

    public function test_saving_settings_keeps_existing_template_values_and_the_application_timezone(): void
    {
        $this->signIn(User::factory()->admin()->create());
        Plan::create(['name' => '跟随站点', 'quota_gib' => 100, 'reset_mode' => ResetMode::SiteDefault, 'is_active' => true]);
        Plan::create(['name' => '独立规则', 'quota_gib' => null, 'reset_mode' => ResetMode::Never, 'is_active' => false]);
        $before = Plan::orderBy('id')->get()->toArray();

        $this->put('/settings/reset', [
            'default_reset_mode' => 'yearly_first_day',
            'business_timezone' => 'America/New_York',
        ])->assertRedirect();

        $this->assertSame($before, Plan::orderBy('id')->get()->toArray());
        $this->assertSame(0, PlanOperation::count());
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_an_operation_record_failure_rolls_back_the_settings(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $this->withoutExceptionHandling();
        SiteResetSettingOperation::creating(fn () => throw new RuntimeException('Operation record unavailable'));

        try {
            $this->put('/settings/reset', ['default_reset_mode' => 'never', 'business_timezone' => 'UTC']);
            $this->fail('The operation record failure must not be swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Operation record unavailable', $exception->getMessage());
        } finally {
            SiteResetSettingOperation::flushEventListeners();
        }

        $this->assertDatabaseHas('site_reset_settings', ['id' => 1, ...$this->defaults()]);
        $this->assertDatabaseCount('site_reset_setting_operations', 0);
    }

    private function defaults(): array
    {
        return ['default_reset_mode' => 'monthly_first_day', 'business_timezone' => 'Asia/Singapore'];
    }
}
