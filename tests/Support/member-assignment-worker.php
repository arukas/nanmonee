<?php

use App\Models\MemberAssignment;
use App\Models\AccessGroup;
use App\Models\Plan;
use App\Models\User;
use App\Models\MemberCredential;
use App\Models\Node;
use App\Models\NodeTrafficBatch;
use App\Http\Controllers\AccessGroupController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\NodeController;
use App\Http\Requests\SavePlanRequest;
use App\Http\Requests\UpdateAccessGroupStatusRequest;
use App\Http\Requests\UpdateNodeApiKeyRequest;
use App\Services\MemberAssignmentService;
use App\Services\MemberCredentialService;
use App\Services\TrafficAccounting;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$arguments = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if (isset($arguments['now'])) {
    CarbonImmutable::setTestNow($arguments['now']);
    \Illuminate\Support\Carbon::setTestNow($arguments['now']);
}
$driver = $arguments['driver'] ?? 'sqlite';
$app['config']->set('database.default', $driver);
if ($driver === 'pgsql') {
    $app['config']->set('database.connections.pgsql.search_path', $arguments['schema']);
} else {
    $app['config']->set('database.connections.sqlite.database', $arguments['database']);
    $app['config']->set('database.connections.sqlite.url', null);
    $app['config']->set('database.connections.sqlite.busy_timeout', 5000);
}
$app['config']->set('session.driver', 'array');
$app['config']->set('cache.default', 'array');
$app['redirect']->setSession($app['session']->driver());
DB::purge($driver);

$pause = null;
if (isset($arguments['pause'])) {
    $pause = function () use ($arguments): void {
        file_put_contents($arguments['pause'], 'ready');
        $deadline = microtime(true) + 5;
        while (! is_file($arguments['release'])) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Timed out waiting for test release');
            }
            usleep(10000);
        }
    };
    if ($arguments['mode'] === 'traffic') {
        NodeTrafficBatch::creating($pause);
    } elseif ($arguments['mode'] === 'node_api_key') {
        Node::saved($pause);
    } elseif (str_starts_with($arguments['mode'], 'credential_')) {
        MemberCredential::saved($pause);
    } elseif ($arguments['mode'] === 'plan') {
        Plan::saved($pause);
    } elseif ($arguments['mode'] === 'disable_group') {
        AccessGroup::saved($pause);
    } elseif ($arguments['mode'] !== 'usage') {
        MemberAssignment::saving($pause);
    }
}

if (isset($arguments['attempt'])) {
    DB::connection()->beforeExecuting(function (string $query) use ($arguments): void {
        if (str_starts_with($query, 'update ')) {
            file_put_contents($arguments['attempt'], 'ready');
        }
    });
}

try {
    if ($arguments['mode'] === 'traffic') {
        app(TrafficAccounting::class)->receive(Node::findOrFail($arguments['node_id']), [
            'batch_id' => $arguments['batch_id'], 'sampled_from' => 1, 'sampled_to' => 2,
            'entries' => [['user_id' => $arguments['member_id'], 'upload_bytes' => 7, 'download_bytes' => 9]],
        ]);
    } elseif ($arguments['mode'] === 'mcp') {
        $app['config']->set('admin-mcp.enabled', true);
        $request = Request::create('/mcp/admin', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_AUTHORIZATION' => 'Bearer '.getenv('NANMONEE_MCP_TEST_BEARER'),
        ], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'member_plan_assign',
                'arguments' => [
                    'member_id' => $arguments['member_id'],
                    'plan_id' => $arguments['plan_id'],
                    'business_timezone' => 'Asia/Singapore',
                    'idempotency_key' => 'simultaneous-plan-assignment',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $response = $app->make(HttpKernel::class)->handle($request);
        $result = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if ($response->getStatusCode() !== 200 || ($result['result']['isError'] ?? true)) {
            throw new RuntimeException('MCP assignment failed: '.$response->getContent());
        }
        echo $result['result']['structuredContent']['call_id'];
    } elseif ($arguments['mode'] === 'node_api_key') {
        $request = UpdateNodeApiKeyRequest::create('/', 'PUT', ['version' => $arguments['version'], 'confirm_rotation' => 1]);
        $request->setContainer($app)->setRedirector($app['redirect']);
        $request->setUserResolver(fn () => User::findOrFail($arguments['actor_id']));
        $request->validateResolved();
        app(NodeController::class)->updateApiKey($request, Node::findOrFail($arguments['node_id']));
    } elseif (str_starts_with($arguments['mode'], 'credential_')) {
        $service = app(MemberCredentialService::class);
        $actor = User::findOrFail($arguments['actor_id']);
        $member = User::findOrFail($arguments['member_id']);
        if ($arguments['mode'] === 'credential_create') {
            $service->create($actor, $member);
        } else {
            $service->rotate($actor, $member, 1, 1);
        }
    } elseif (in_array($arguments['mode'], ['plan', 'disable_group'])) {
        $actor = User::findOrFail($arguments['actor_id']);
        $plan = Plan::findOrFail($arguments['plan_id']);
        $requestClass = $arguments['mode'] === 'plan' ? SavePlanRequest::class : UpdateAccessGroupStatusRequest::class;
        $request = $requestClass::create('/', 'PUT', $arguments['mode'] === 'plan' ? [
            'name' => $plan->name, 'quota_unlimited' => $plan->quota_gib === null,
            'quota_gib' => $plan->quota_gib, 'reset_mode' => $plan->reset_mode->value,
            'access_group_ids' => $arguments['access_group_ids'],
        ] : ['is_active' => false]);
        $request->setContainer($app)->setRedirector($app['redirect']);
        $request->setUserResolver(fn () => $actor);
        $request->validateResolved();
        if ($arguments['mode'] === 'plan') {
            app(PlanController::class)->update($request, $plan);
        } else {
            app(AccessGroupController::class)->updateStatus($request, AccessGroup::findOrFail($arguments['group_id']));
        }
    } elseif ($arguments['mode'] === 'usage') {
        DB::transaction(function () use ($arguments, $pause): void {
            DB::table('member_assignments')->where('user_id', $arguments['member_id'])->incrementEach(['upload_bytes' => 7, 'download_bytes' => 9]);
            if ($pause) {
                $pause();
            }
        });
    } elseif ($arguments['mode'] === 'reset') {
        app(MemberAssignmentService::class)->resetUsage(User::findOrFail($arguments['actor_id']), User::findOrFail($arguments['member_id']));
    } elseif ($arguments['mode'] === 'auto') {
        app(MemberAssignmentService::class)->resetAutomatically(User::findOrFail($arguments['member_id']));
    } else {
        app(MemberAssignmentService::class)->save(
            User::findOrFail($arguments['actor_id']),
            User::findOrFail($arguments['member_id']),
            [
                'plan_id' => $arguments['plan_id'],
                'expires_at' => $arguments['expires_at'] ?? null,
                'business_timezone' => 'Asia/Singapore',
            ],
        );
    }
} catch (ValidationException $exception) {
    if (! ($arguments['expect_validation'] ?? false)) {
        throw $exception;
    }
    echo json_encode($exception->errors(), JSON_UNESCAPED_UNICODE).PHP_EOL;
}
