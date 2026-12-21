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
    public function testMySqlOwnerAndPayloadIdentityAreByteExactAndRenewalIsIdempotent(): void
    {
        $dsn = getenv('GT_MYSQL_DSN');
        $username = getenv('GT_MYSQL_USER');
        $password = getenv('GT_MYSQL_PASSWORD');
        if (!is_string($dsn) || $dsn === '' || !is_string($username) || !is_string($password)) {
            self::fail('MySQL integration environment variables are required for this test group.');
        }
        $pdo = new PDO($dsn, $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $prefix = 'gtc' . bin2hex(random_bytes(4)) . '_';
        $backend = new PdoLockBackend($pdo, $prefix);
        $clock = new \GouveaTech\Cache\Tests\Support\FrozenClock(new \DateTimeImmutable('2030-01-01T00:00:00Z'));
        $locks = new LockManager($backend, $clock, new \GouveaTech\Cache\Tests\Support\SequenceOwnerIdGenerator());
        $lease = $locks->tryAcquire('identity', 30);
        self::assertNotNull($lease);
        self::assertTrue($lease->renew(30), 'Renewing to the stored expiry must not look like a lost lease.');
        $hash = hash('sha256', 'identity');
        self::assertFalse($backend->renew($hash, 'OWNER-1', 1_893_456_000_000, 1_893_456_090_000));
        self::assertFalse($backend->release($hash, 'OWNER-1'));
        self::assertFalse($backend->release($hash, 'owner-1 '));
        self::assertTrue($lease->release());

        $store = new PdoStore($pdo, $prefix);
        $store->put('entry', 'AbC', null, 0);
        self::assertFalse($store->deleteIfValue('entry', 'abc'));
        self::assertSame('AbC', $store->fetch('entry', 0));
        self::assertTrue($store->deleteIfValue('entry', 'AbC'));
    }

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
