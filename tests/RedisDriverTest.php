<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Tests;

use DateTimeImmutable;
use GouveaTech\Cache\CachePool;
use GouveaTech\Cache\Codec\SafeValueCodec;
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Cache\Store\RedisStore;
use GouveaTech\Cache\Tests\Support\FrozenClock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Redis;

#[Group('redis')]
final class RedisDriverTest extends TestCase
{
    public function testRealRedisStoreExpiryVersioningAndLocks(): void
    {
        $host = getenv('GT_REDIS_HOST');
        if (!class_exists(Redis::class) || !is_string($host) || $host === '') {
            self::markTestSkipped('A real Redis extension and GT_REDIS_HOST service are required.');
        }
        $redis = new Redis();
        if (!$redis->connect($host, (int) (getenv('GT_REDIS_PORT') ?: 6379), 1.0)) {
            self::fail('Configured Redis test service could not be reached.');
        }
        $prefix = 'gtcachetest' . bin2hex(random_bytes(8)) . ':';
        $store = new RedisStore($redis, $prefix);
        $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        $pool = new CachePool($store, new SafeValueCodec(), $clock);
        self::assertTrue($pool->save($pool->getItem('redis')->set('live')->expiresAfter(2)));
        self::assertSame('live', $pool->getItem('redis')->get());
        self::assertTrue($pool->save($pool->getItem('forever')->set('unbounded')->expiresAfter(PHP_INT_MAX)));
        self::assertSame('unbounded', $pool->getItem('forever')->get(), 'Redis must accept an effectively unbounded TTL.');
        $pool->invalidateTag('one');
        self::assertFalse($pool->hasItem('missing'));

        $locks = new LockManager(new \GouveaTech\Cache\Lock\RedisLockBackend($redis, $prefix . 'lock:'));
        $lease = $locks->tryAcquire('redis-lock', 2);
        self::assertNotNull($lease);
        self::assertNull($locks->tryAcquire('redis-lock', 2));
        self::assertTrue($lease->renew(3));
        self::assertTrue($lease->release());

        $redis->close();
    }
}
