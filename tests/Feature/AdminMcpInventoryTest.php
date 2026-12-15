<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateAdminMcp;
use App\Mcp\AdminServer;
use App\Models\AdminMcpToken;
use Laravel\Mcp\Server\Transport\FakeTransporter;
use Tests\TestCase;

class AdminMcpInventoryTest extends TestCase
{
    public function test_documented_tools_match_registration_and_read_only_hints_for_every_scope_combination(): void
    {
        $inventory = json_decode(file_get_contents(base_path('docs/admin-mcp-tools.json')), flags: JSON_THROW_ON_ERROR);
        $this->assertIsList($inventory);
        $scopes = array_keys(AdminMcpToken::SCOPES);
        $documented = [];
        foreach ($inventory as $entry) {
            $this->assertIsString($entry->name);
            $this->assertArrayNotHasKey($entry->name, $documented);
            $this->assertIsBool($entry->read_only);
            $this->assertIsList($entry->requires);
            $this->assertSame([], array_diff($entry->requires, $scopes), $entry->name);
            $this->assertSame($entry->requires, array_unique($entry->requires), $entry->name);
            $documented[$entry->name] = $entry;
        }

        $server = new AdminServer(new FakeTransporter());
        $server->start();
        $combinations = [[]];
        foreach ($scopes as $scope) {
            foreach ($combinations as $granted) {
                $combinations[] = [...$granted, $scope];
            }
        }

        foreach ($combinations as $granted) {
            $token = new AdminMcpToken();
            $token->scopes = $granted;
            request()->attributes->set(AuthenticateAdminMcp::TOKEN_ATTRIBUTE, $token);

            $expected = [];
            foreach ($documented as $name => $entry) {
                if (array_diff($entry->requires, $granted) === []) {
                    $expected[$name] = $entry->read_only;
                }
            }

            $actual = [];
            foreach ($server->createContext()->tools() as $tool) {
                $this->assertArrayNotHasKey($tool->name(), $actual);
                $actual[$tool->name()] = $tool->annotations()['readOnlyHint'];
            }

            ksort($expected);
            ksort($actual);
            $this->assertSame($expected, $actual, 'Granted scopes: '.implode(', ', $granted));
        }
    }
}
