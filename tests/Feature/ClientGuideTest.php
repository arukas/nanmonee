<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DatabaseSnapshot;
use Tests\TestCase;

class ClientGuideTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('roles')]
    public function test_signed_in_users_can_read_the_guide_without_creating_business_data(bool $admin): void
    {
        $user = User::factory()->create(['is_admin' => $admin]);
        $before = $this->snapshot();
        $page = $this->signIn($user)->get('https://localhost/help?member_id=999&token=untrusted-input')->assertOk()
            ->assertSee('aria-current="page"', false)->assertSee('Mihomo · v1.19.32 · YAML')->assertSee('sing-box · v1.14.3 · JSON')
            ->assertSee('Quantumult X · v1.9.0 build 965+')->assertSee('v2rayN · v7.14.0 · TXT')
            ->assertSee('Shadowrocket（小火箭） · '.\App\Subscriptions\SubscriptionFormat::Shadowrocket->versionLabel().' · YAML')
            ->assertSee('使用配置')->assertSee('打开小火箭底部「配置」')->assertSee('保留默认 User-Agent（UA）')
            ->assertSee('一次导入节点和分流规则')->assertSee('nanmonee-shadowrocket.yaml')->assertDontSee('nanmonee-shadowrocket.txt')
            ->assertSee('通用订阅链接')->assertSee('age 加密订阅')->assertSee('手动下载配置')
            ->assertSee('Mihomo / Clash 获取 YAML')->assertSee('sing-box 获取 JSON')
            ->assertSee('Quantumult X 获取节点资源')->assertSee('[server_remote]')
            ->assertSee('浏览器和未识别的客户端默认获取 v2rayN Base64')->assertSee('未开启 v2rayN 时，这两类请求会被拒绝')
            ->assertSee('nanmonee-mihomo.yaml')->assertSee('nanmonee-sing-box.json')
            ->assertSee('下载 nanmonee-qx.conf 后从文件导入')->assertSee('nanmonee-v2rayn.txt')
            ->assertDontSee('完整配置链接')->assertDontSee('untrusted-input')->assertDontSee('/api/subscriptions/', false);
        if ($admin) {
            $page->assertSee('https://localhost/members', false)->assertDontSee('https://localhost/subscription', false);
        } else {
            $this->assertSame(6, substr_count($page->getContent(), 'href="https://localhost/subscription#subscription-link"'));
            foreach (['mihomo', 'sing-box', 'qx', 'v2rayn', 'shadowrocket'] as $format) {
                $page->assertSee('href="#'.$format.'"', false)->assertDontSee('href="https://localhost/subscription#'.$format.'"', false);
            }
            $this->get('https://localhost/subscription')->assertOk()->assertSee('未分配套餐')
                ->assertSee('href="https://localhost/help"', false);
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function roles(): array
    {
        return ['member' => [false], 'admin' => [true]];
    }

    public function test_personal_templates_return_to_the_common_subscription_link(): void
    {
        $this->signIn(User::factory()->create(['is_admin' => false]));

        foreach (['mihomo', 'sing-box', 'qx', 'shadowrocket'] as $format) {
            $this->get('https://localhost/subscription/templates/'.$format)->assertOk()
                ->assertSee('href="https://localhost/subscription#subscription-link"', false)
                ->assertSee('通用订阅链接')->assertSee('手动下载配置')
                ->assertSee('/subscription/templates/shadowrocket', false);
        }
        $this->get('https://localhost/subscription/templates/shadowrocket')->assertOk()->assertSee('MATCH,PROXY');
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('https://localhost/help')->assertRedirect('https://localhost/login');
    }

    #[DataProvider('blockedSessions')]
    public function test_the_guide_respects_existing_account_and_session_restrictions(array $attributes, bool $stale, string $destination): void
    {
        $this->signIn(User::factory()->create($attributes));
        if ($stale) {
            $this->withSession(['auth_version' => -1]);
        }
        $this->get('https://localhost/help')->assertRedirect('https://localhost/'.$destination);
    }

    public static function blockedSessions(): array
    {
        return [
            'inactive' => [['is_active' => false], false, 'login'],
            'stale session' => [[], true, 'login'],
        ];
    }

    public function test_members_can_read_the_guide_while_using_an_initial_password(): void
    {
        $this->signIn(User::factory()->create(['must_change_password' => true]));

        $this->get('https://localhost/help')->assertOk()
            ->assertSee('Mihomo · v1.19.32 · YAML')
            ->assertSee('sing-box · v1.14.3 · JSON');
    }

    private function snapshot(): array
    {
        return DatabaseSnapshot::take();
    }
}
