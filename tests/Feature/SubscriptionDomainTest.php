<?php

namespace Tests\Feature;

use App\Models\SiteResetSetting;
use App\Models\SiteResetSettingOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionDomainTest extends TestCase
{
    use RefreshDatabase;

    private const string URL = 'https://panel.example.com/settings/subscription-domains';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://panel.example.com']);
    }

    public function test_admin_saves_an_ordered_list_and_can_clear_it_without_changing_reset_settings(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin)->get(self::URL)->assertOk()->assertSee('备用域名')->assertSee('panel.example.com');
        $setting = SiteResetSetting::findOrFail(1);
        $before = $setting->only(['business_timezone', 'default_reset_mode']);
        $payload = ['domains' => "  HTTPS://Sub.Example.com/\r\n \r\nbackup.example.net  ", 'prefer_backup' => '1'];
        $this->put(self::URL, $payload)->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->get(self::URL)->assertOk()->assertSee("sub.example.com\nbackup.example.net");
        $this->assertSame(['sub.example.com', 'backup.example.net'], $setting->refresh()->subscription_domains);
        $this->assertTrue($setting->prefer_subscription_domain);
        $this->put(self::URL, $payload)->assertSessionHasNoErrors();
        $operation = SiteResetSettingOperation::sole();
        $this->assertSame($admin->id, $operation->actor_id);
        $this->assertSame($setting->subscription_domains, $operation->values_after['subscription_domains']);
        $this->get('https://panel.example.com/operations?type=setting')->assertOk()->assertSee('备用订阅域名')->assertSee('backup.example.net');
        $this->put(self::URL, ['domains' => '', 'prefer_backup' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($setting->refresh()->subscription_domains);
        $this->assertFalse($setting->prefer_subscription_domain);
        $this->assertSame($before, $setting->only(array_keys($before)));
        $this->assertDatabaseCount('site_reset_setting_operations', 2);
    }

    public function test_only_admin_over_https_may_change_domains_and_unsafe_hosts_are_rejected(): void
    {
        $this->get(self::URL)->assertRedirect();
        $this->signIn(User::factory()->create())->get(self::URL)->assertForbidden();
        $this->put(self::URL, ['domains' => 'sub.example.com'])->assertForbidden();
        $this->signIn(User::factory()->admin()->create())->put(str_replace('https:', 'http:', self::URL), ['domains' => 'test.example'])->assertBadRequest();
        foreach (['http://sub.example', 'https://user@sub.example', 'localhost', '*.example.org', '127.0.0.1', 'a.example:443',
            'a.test/path', 'a.test?x=1', 'a.example#fragment', 'a.example\\@evil.org', 'a..example', "a.test\nA.TEST", 'PANEL.example.com', ['bad']] as $host) {
            $this->from(self::URL)->put(self::URL, ['domains' => $host])->assertSessionHasErrors('domains');
        }
        $this->assertNull(SiteResetSetting::findOrFail(1)->subscription_domains);
        $this->assertDatabaseCount('site_reset_setting_operations', 0);
    }
}
