<?php

namespace Tests\Integration;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Horizon;
use Tests\Support\RuntimeProbeJob;
use Tests\TestCase;

class ValkeyCompatibilityTest extends TestCase
{
    public function test_cache_sessions_lua_and_a_retrying_worker_share_db_zero(): void
    {
        $this->assertSame('1', getenv('NANMONEE_RUNTIME_TEST'), 'Run only with explicit isolated runtime-test settings.');
        $prefix = 'nanmonee_runtime_test_'.bin2hex(random_bytes(12)).':';
        config([
            'database.redis.options.prefix' => $prefix,
            'database.redis.default.database' => 0,
            'database.redis.cache.database' => 0,
            'cache.default' => 'redis',
            'cache.prefix' => 'cache:',
            'session.driver' => 'redis',
            'queue.default' => 'redis',
            'queue.connections.redis.queue' => 'probe',
            'horizon.prefix' => $prefix.'horizon:',
        ]);
        Horizon::use('default');
        app('redis')->purge('default');
        app('redis')->purge('cache');
        app('redis')->purge('horizon');
        app('cache')->forgetDriver('redis');
        app('session')->forgetDrivers();

        try {
            $this->assertSame(0, Redis::connection()->client()->getDBNum());
            $this->assertSame(0, Redis::connection('cache')->client()->getDBNum());
            Cache::put('probe', 'cached', 60);
            $this->assertSame('cached', Cache::get('probe'));
            $this->assertGreaterThan(0, Redis::connection('cache')->ttl('cache:probe'));
            $lock = Cache::lock('probe-lock', 30);
            $this->assertTrue($lock->get());
            $this->assertFalse(Cache::lock('probe-lock', 30)->get());
            $this->assertTrue($lock->release());

            $session = app('session')->driver();
            $session->start();
            $session->put('probe', 'session');
            $session->save();
            app('session')->forgetDrivers();
            $restored = app('session')->driver();
            $restored->setId($session->getId());
            $restored->start();
            $this->assertSame('session', $restored->get('probe'));
            $restored->getHandler()->destroy($restored->getId());

            $jobId = Queue::push(new RuntimeProbeJob());
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'probe', '--once' => true, '--tries' => 2, '--backoff' => 0]));
            }
            $this->assertSame(2, (int) Cache::get('job-attempts'));
            $this->assertSame('ok', Cache::get('job-result'));
            $this->assertSame(0, Queue::size('probe'));
            $this->assertSame('completed', app(JobRepository::class)->getJobs([$jobId])->sole()->status);
        } finally {
            foreach (['default', 'cache'] as $name) {
                $client = Redis::connection($name)->client();
                $cursor = '0';
                do {
                    [$cursor, $keys] = $client->rawCommand('SCAN', $cursor, 'MATCH', $prefix.'*', 'COUNT', 100);
                    foreach ($keys as $key) {
                        $this->assertStringStartsWith($prefix, $key);
                        $client->rawCommand('DEL', $key);
                    }
                } while ((int) $cursor !== 0);
            }
        }
    }
}
