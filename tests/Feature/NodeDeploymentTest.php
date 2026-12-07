<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class NodeDeploymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_admins_get_per_node_deployment_details_and_an_install_script(): void
    {
        config(['app.url' => 'https://panel.example.test']);
        $this->signIn(User::factory()->admin()->create());
        $vps = $this->makeVps();
        $node = $this->makeNode(['port' => 443], $vps);

        $this->get(route('nodes.deploy', $node))->assertOk()
            ->assertSee('nanmonee-node@'.$node->id.'.service')
            ->assertSee('/etc/nanmonee-node/nodes/'.$node->id.'.json')
            ->assertSee('/var/lib/nanmonee-node/'.$node->id)
            ->assertSee('node-'.$node->id.'-install.sh')
            ->assertSee('root&#64;'.$vps->public_address, false);

        $response = $this->get(route('nodes.install', $node))->assertOk()
            ->assertHeader('Content-Type', 'text/x-shellscript; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="node-'.$node->id.'-install.sh"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $body = $response->getContent();
        $this->assertStringContainsString('NODE_ID='.$node->id, $body);
        $this->assertStringContainsString('NODE_PORT=443', $body);
        $this->assertStringContainsString('"node_id": '.$node->id, $body);
        $this->assertStringContainsString('"token": "'.$node->api_key.'"', $body);
        $this->assertStringContainsString('"data_dir": "/var/lib/nanmonee-node/'.$node->id.'"', $body);
        $this->assertStringContainsString('"secret": "__CONTROL_SECRET__"', $body, 'The control secret must be generated on the VPS, not baked into the download.');
        $this->assertStringContainsString('"listen": "__CONTROL_LISTEN__"', $body);
        $this->assertStringContainsString('AmbientCapabilities=CAP_NET_BIND_SERVICE', $body);
        $this->assertStringContainsString('CapabilityBoundingSet=CAP_NET_BIND_SERVICE', $body);
        $this->assertStringContainsString('StateDirectory=nanmonee-node/%i', $body);
        $this->assertStringContainsString('systemctl enable "$SERVICE"', $body);
        $this->assertStringContainsString('systemctl restart "$SERVICE"', $body);
        $this->assertStringContainsString("cat > \"\$UNIT\" <<'UNIT'\n".rtrim(file_get_contents(resource_path('deploy/nanmonee-node@.service')))."\nUNIT", $body);
        $this->assertStringNotContainsString('node.example', $body);
    }

    public function test_same_protocol_nodes_get_distinct_state_directories_and_rotation_is_not_baked_in(): void
    {
        config(['app.url' => 'https://panel.example.test']);
        $this->signIn(User::factory()->admin()->create());
        $vps = $this->makeVps();
        $first = $this->makeNode(['port' => 443], $vps);
        $second = $this->makeNode(['port' => 8443], $vps);

        $one = $this->get(route('nodes.api-config', $first))->assertOk()->json('traffic.data_dir');
        $two = $this->get(route('nodes.api-config', $second))->assertOk()->json('traffic.data_dir');
        $this->assertSame('/var/lib/nanmonee-node/'.$first->id, $one);
        $this->assertSame('/var/lib/nanmonee-node/'.$second->id, $two);
        $this->assertNotSame($one, $two);
        $this->assertStringContainsString('"/var/lib/nanmonee-node/'.$second->id.'"', $this->get(route('nodes.install', $second))->getContent());
    }

    public function test_members_cannot_read_deployment_details_or_download_scripts(): void
    {
        config(['app.url' => 'https://panel.example.test']);
        $vps = $this->makeVps();
        $node = $this->makeNode([], $vps);
        $this->signIn(User::factory()->create());

        $this->get(route('nodes.deploy', $node))->assertForbidden();
        $this->get(route('nodes.install', $node))->assertForbidden();
    }

    public function test_control_port_allocation_reserves_stopped_instances(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $body = $this->get(route('nodes.install', $this->makeNode()))->assertOk()->getContent();
        $start = strpos($body, 'if [ -z "$listen" ]; then');
        $allocation = substr($body, $start, strpos($body, "\nfi", $start) + 3 - $start);
        $directory = sys_get_temp_dir().'/nanmonee-install-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        file_put_contents($directory.'/stopped.json', '{"control":{"listen":"127.0.0.1:39480"}}');

        try {
            $probe = new Process(['sh', '-c', 'CONFIG_DIR='.escapeshellarg($directory).'; NODE_PORT=443; listen=""; ss() { :; }; '.$allocation.'; printf "%s" "$listen"']);
            $probe->mustRun();
            $this->assertSame('127.0.0.1:39481', $probe->getOutput());
        } finally {
            unlink($directory.'/stopped.json');
            rmdir($directory);
        }
    }

    public function test_ipv6_vps_deployment_uses_a_bracketed_scp_host(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $node = $this->makeNode([], $this->makeVps(['public_address' => '2001:db8::1']));
        $this->get(route('nodes.deploy', $node))->assertOk()->assertSee('root&#64;[2001:db8::1]:/root/', false);
    }

}
