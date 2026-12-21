<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Tests;

use GouveaTech\Cache\CachePool;
use GouveaTech\Cache\Codec\SafeValueCodec;
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Cache\Lock\PdoLockBackend;
use GouveaTech\Cache\Store\PdoStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use PDO;

#[Group('mysql')]
final class MySqlDriverTest extends TestCase
{
    public function testRealMySqlCacheAndLockBackends(): void
    {
        $dsn = getenv('GT_MYSQL_DSN');
        $username = getenv('GT_MYSQL_USER');
        $password = getenv('GT_MYSQL_PASSWORD');
        if (!is_string($dsn) || $dsn === '' || !is_string($username) || !is_string($password)) {
            self::fail('MySQL integration environment variables are required for this test group.');
        }
        $pdo = new PDO($dsn, $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $prefix = 'gtc' . bin2hex(random_bytes(4)) . '_';
        $pool = new CachePool(new PdoStore($pdo, $prefix), new SafeValueCodec());
        self::assertTrue($pool->save($pool->getItem('mysql')->set('stored')->expiresAfter(30)));
        self::assertSame('stored', $pool->getItem('mysql')->get());

        $locks = new LockManager(new PdoLockBackend($pdo, $prefix));
        $lease = $locks->tryAcquire('resource', 5);
        self::assertNotNull($lease);
        self::assertNull($locks->tryAcquire('resource', 5));
        self::assertTrue($lease->renew(8));
        self::assertTrue($lease->release());
    }
}
