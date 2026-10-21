<?php

namespace RiseTechApps\Monitoring\Tests\Feature;

use Illuminate\Support\Facades\Redis;

/** CountersTest no Redis local (db de teste): pipeline de HINCRBY num hash por hora. */
class CountersRedisTest extends CountersTest
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $connection = [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', 6379),
            'password' => env('REDIS_PASSWORD'),
            'database' => (int) env('REDIS_TEST_DB', 15),
        ];

        $app['config']->set('database.redis.client', 'predis');
        $app['config']->set('database.redis.options.prefix', 'monitoring_test:');
        $app['config']->set('database.redis.default', $connection);
        $app['config']->set('database.redis.cache', $connection);
        $app['config']->set('cache.default', 'redis');
        $app['config']->set('cache.stores.redis', ['driver' => 'redis', 'connection' => 'cache']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if ((int) env('REDIS_TEST_DB', 15) === 0) {
            $this->fail('REDIS_TEST_DB must not be 0: the test database is flushed.');
        }

        try {
            Redis::connection('cache')->flushdb();
        } catch (\Throwable $exception) {
            $this->markTestSkipped('Redis not available: ' . $exception->getMessage());
        }
    }

    protected function tearDown(): void
    {
        try {
            Redis::connection('cache')->flushdb();
        } catch (\Throwable) {
        }

        parent::tearDown();
    }

    public function test_counters_live_in_one_hash_per_hour_with_ttl(): void
    {
        \RiseTechApps\Monitoring\Support\Counters::increment('cache', 'hit', 3);
        \RiseTechApps\Monitoring\Support\Counters::flush();

        $keys = Redis::connection('cache')->keys('*monitoring:counters:cache:*');

        $this->assertCount(1, $keys);
        $key = str_replace('monitoring_test:', '', $keys[0]);
        $this->assertSame('3', Redis::connection('cache')->hget($key, 'hit'));
        $this->assertGreaterThan(0, Redis::connection('cache')->ttl($key));
    }
}
