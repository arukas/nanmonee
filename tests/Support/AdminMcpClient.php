<?php

namespace Tests\Support;

use App\Models\AdminMcpToken;
use App\Models\User;
use Illuminate\Testing\TestResponse;

trait AdminMcpClient
{
    /** @return array{string, AdminMcpToken} */
    private function issueMcpToken(User $user, array $scopes = [], string $name = '测试客户端'): array
    {
        $response = $this->signIn($user)->post(route('settings.mcp.store'), [
            'name' => $name,
            'days' => 7,
            'scopes' => $scopes,
        ])->assertOk();

        return [$response->viewData('plain'), $response->viewData('token')];
    }

    private function mcp(string $method, ?string $bearer = null, array $params = [], array $headers = [], bool $secure = false): TestResponse
    {
        return $this->postJson($secure ? 'https://localhost/mcp/admin' : 'http://localhost/mcp/admin', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => (object) $params,
        ], [
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2025-11-25',
            ...($bearer === null ? [] : ['Authorization' => 'Bearer '.$bearer]),
            ...$headers,
        ]);
    }

    private function mcpTool(string $bearer, string $tool, array $arguments = [], bool $secure = false): TestResponse
    {
        return $this->mcp('tools/call', $bearer, ['name' => $tool, 'arguments' => (object) $arguments], secure: $secure);
    }
}
