<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Tests;

use DateTimeImmutable;
use GouveaTech\Cache\CachePool;
use GouveaTech\Cache\Codec\SafeValueCodec;
use GouveaTech\Cache\Exception\CacheException;
use GouveaTech\Cache\Exception\LockException;
use GouveaTech\Cache\Lock\FileLockBackend;
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Cache\Store\FileStore;
use GouveaTech\Cache\Store\PdoStore;
use GouveaTech\Cache\Tests\Support\FrozenClock;
use PHPUnit\Framework\TestCase;
use PDO;

final class DriverTest extends TestCase
{
    public function testFileStorePersistsValuesAndRejectsEntrySymlinks(): void
    {
        $root = $this->temporaryDirectory();
        try {
            $pool = new CachePool(new FileStore($root), new SafeValueCodec());
            $pool->save($pool->getItem('durable')->set("binary\x00value"));
            self::assertSame("binary\x00value", $pool->getItem('durable')->get());

            $key = 'symlink-probe';
            $hash = hash('sha256', $key);
            $entryDirectory = $root . DIRECTORY_SEPARATOR . 'entries' . DIRECTORY_SEPARATOR . substr($hash, 0, 2);
            $outside = $root . '-outside';
            if (@file_put_contents($outside, 'do not read this') === false) {
                self::fail('Could not create the isolated symlink target.');
            }
            if (!is_dir($entryDirectory)) {
                mkdir($entryDirectory, 0700, true);
            }
            $linkPath = $entryDirectory . DIRECTORY_SEPARATOR . $hash . '.entry';
            if (!@symlink($outside, $linkPath)) {
                @unlink($outside);
                self::assertFalse(file_exists($linkPath), 'The operating system denied creation of the test symlink.');
                return;
            }
            try {
                (new FileStore($root))->fetch($key, time());
                self::fail('File store must reject a symbolic-link entry.');
            } catch (CacheException $exception) {
                self::assertSame('File store entry cannot be a symbolic link.', $exception->getMessage());
            }
            self::assertSame('do not read this', file_get_contents($outside));
            @unlink($linkPath);
            @unlink($outside);
        } finally {
            $this->removeTree($root);
        }
    }

    public function testFileStoreUsesBoundedLockFileShards(): void
    {
        $root = $this->temporaryDirectory();
        try {
            $store = new FileStore($root);
            for ($index = 0; $index < 300; ++$index) {
                $store->put('entry-' . $index, 'value', null, 0);
            }

            $lockFiles = glob($root . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . 'entry-*.lock');
            self::assertIsArray($lockFiles);
            self::assertLessThanOrEqual(256, count($lockFiles));
        } finally {
            $this->removeTree($root);
        }
    }

    public function testFileStoreRejectsSymlinkedLockShard(): void
    {
        $root = $this->temporaryDirectory();
        $outside = $root . '-outside';
        try {
            $store = new FileStore($root);
            $key = 'file-lock-symlink';
            $shard = substr(hash('sha256', $key), 0, 2);
            $lockPath = $root . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . 'entry-' . $shard . '.lock';
            file_put_contents($outside, 'untouched');
            if (!@symlink($outside, $lockPath)) {
                self::assertFalse(file_exists($lockPath), 'The operating system denied the test symlink.');
                return;
            }

            try {
                $store->fetch($key, 0);
                self::fail('File store must reject a symlinked lock shard.');
            } catch (CacheException $exception) {
                self::assertSame('File store lock cannot be a symbolic link.', $exception->getMessage());
            }
            self::assertSame('untouched', file_get_contents($outside));
        } finally {
            @unlink($outside);
            $this->removeTree($root);
        }
    }

    public function testFileLockCoordinatesIndependentProcessesAndRejectsWrongOwnerRelease(): void
    {
        self::assertTrue(function_exists('proc_open'), 'proc_open is required for real process-lock tests.');
        $root = $this->temporaryDirectory();
        $barrier = $root . DIRECTORY_SEPARATOR . 'ready.txt';
        $script = __DIR__ . '/Support/file-lock-worker.php';
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, $script, $root, $barrier, '500'], $descriptors, $pipes, dirname(__DIR__));
        if (!is_resource($process)) {
            $this->removeTree($root);
            self::fail('Could not start the real file-lock worker process.');
        }
        fclose($pipes[0]);
        $deadline = microtime(true) + 2.0;
        while (!is_file($barrier) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        self::assertFileExists($barrier);
        $backend = new FileLockBackend($root);
        $manager = new LockManager($backend);
        self::assertNull($manager->tryAcquire('shared-worker-test', 3));
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stdout . $stderr);
        $lease = (new LockManager(new FileLockBackend($root)))->tryAcquire('shared-worker-test', 3);
        if ($lease === null) {
            self::fail('File lock could not be reacquired after the worker released it.');
        }
        $lease->release();
        $this->removeTree($root);
    }

    public function testFileLockRejectsSymlinkedGuardPath(): void
    {
        $root = $this->temporaryDirectory();
        $outside = $root . '-outside';
        try {
            $backend = new FileLockBackend($root);
            $name = 'guard-symlink';
            $guardName = 'shard-' . substr(hash('sha256', $name), 0, 2) . '.lock';
            $guardPath = $root . DIRECTORY_SEPARATOR . 'guards' . DIRECTORY_SEPARATOR . $guardName;
            file_put_contents($outside, 'untouched');
            if (!@symlink($outside, $guardPath)) {
                self::assertFalse(file_exists($guardPath), 'The operating system denied the test symlink.');
                return;
            }
            try {
                $backend->tryAcquire($name, 'owner', 1_000, 2_000);
                self::fail('File lock must reject a symlinked guard path.');
            } catch (LockException $exception) {
                self::assertSame('File lock guard cannot be a symbolic link.', $exception->getMessage());
            }
            self::assertSame('untouched', file_get_contents($outside));
        } finally {
            @unlink($outside);
            $this->removeTree($root);
        }
    }

    public function testWorkerInterruptionLeavesAnUnexpiredLeaseFailClosed(): void
    {
        $root = $this->temporaryDirectory();
        $barrier = $root . DIRECTORY_SEPARATOR . 'interrupted-ready.txt';
        $script = __DIR__ . '/Support/file-lock-worker.php';
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, $script, $root, $barrier, '5000'], $descriptors, $pipes, dirname(__DIR__));
        if (!is_resource($process)) {
            $this->removeTree($root);
            self::fail('Could not start the synthetic interrupted lock worker.');
        }
        fclose($pipes[0]);
        $deadline = microtime(true) + 2.0;
        while (!is_file($barrier) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        self::assertFileExists($barrier);
        self::assertTrue(proc_terminate($process));
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $manager = new LockManager(new FileLockBackend($root));
        self::assertNull($manager->tryAcquire('shared-worker-test', 3));
        $this->removeTree($root);
    }

    public function testArrayStoreHonorsEntryAndByteCapacity(): void
    {
        $store = new \GouveaTech\Cache\Store\ArrayStore(2, 512, 2, 600);
        $store->put('first', str_repeat('a', 300), null, 0);
        $store->put('second', str_repeat('b', 301), null, 0);
        self::assertNull($store->fetch('first', 0));
        self::assertSame(str_repeat('b', 301), $store->fetch('second', 0));
        $store->put('second', str_repeat('c', 400), null, 0);
        self::assertSame(str_repeat('c', 400), $store->fetch('second', 0));
    }

    public function testPdoSqliteStoreAndLocksAreAtomicAndPersistent(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is unavailable.');
        }
        $root = $this->temporaryDirectory();
        try {
            $path = $root . DIRECTORY_SEPARATOR . 'cache.sqlite';
            $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $store = new PdoStore($pdo);
            $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
            $pool = new CachePool($store, new SafeValueCodec(), $clock);
            self::assertTrue($pool->save($pool->getItem('pdo')->set('stored')->expiresAfter(30)));
            self::assertSame('stored', $pool->getItem('pdo')->get());

            $locks = new LockManager(new \GouveaTech\Cache\Lock\PdoLockBackend($pdo), $clock);
            $first = $locks->tryAcquire('resource', 5);
            self::assertNotNull($first);
            self::assertNull($locks->tryAcquire('resource', 5));
            self::assertTrue($first->renew(8));
            self::assertTrue($first->release());
            self::assertFalse($first->release());
        } finally {
            unset($pool, $store, $pdo);
            $this->removeTree($root);
        }
    }

    public function testPdoLockRenewalSucceedsWhenTheStoredExpiryDoesNotChange(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $backend = new \GouveaTech\Cache\Lock\PdoLockBackend($pdo);
        $locks = new LockManager($backend, $clock);
        $lease = $locks->tryAcquire('same-expiry', 30);
        self::assertNotNull($lease);
        self::assertTrue($lease->renew(30), 'Renewing within the same instant keeps ownership.');
        self::assertFalse($backend->renew('same-expiry', 'someone-else', 0, 99_999_999_999_999));
        self::assertFalse($backend->release('same-expiry', 'someone-else'));
        self::assertTrue($lease->release());
    }

    public function testPdoStoreFailsLoudlyWhenTheConnectionDoesNotThrow(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $store = new PdoStore($pdo);
        $pdo->exec('DROP TABLE gtc_cache_entries');
        $pdo->exec('CREATE TABLE gtc_cache_entries (cache_key TEXT PRIMARY KEY, payload TEXT NOT NULL CHECK (length(payload) < 0), expires_at INTEGER)');
        $pool = new CachePool($store, new SafeValueCodec());
        $this->expectException(CacheException::class);
        $pool->save($pool->getItem('lost')->set('value'));
    }

    public function testRedisStoreTreatsAnOversizedForeignEntryAsAMiss(): void
    {
        $client = new class () {
            /** @var array<string, string> */
            public array $data = [];

            public function get(string $key): string|false
            {
                return $this->data[$key] ?? false;
            }

            /** @var list<int> */
            public array $ttls = [];

            /** @param array<string, int>|null $options */
            public function set(string $key, string $value, ?array $options = null): bool
            {
                $this->data[$key] = $value;
                if (isset($options['ex'])) {
                    $this->ttls[] = $options['ex'];
                }

                return true;
            }

            public function del(string $key): int
            {
                unset($this->data[$key]);

                return 1;
            }

            public function incr(string $key): int
            {
                return 1;
            }

            /** @param list<string> $arguments */
            public function eval(string $script, array $arguments = [], int $keys = 0): int
            {
                return 0;
            }
        };
        $store = new \GouveaTech\Cache\Store\RedisStore($client, 'audit:', 256);
        $client->data['audit:entry:' . hash('sha256', 'foreign')] = str_repeat('x', 1_000);
        self::assertNull($store->fetch('foreign', 0));
        $store->put('foreign', 'fresh', null, 0);
        self::assertSame('fresh', $store->fetch('foreign', 0));

        $store->put('forever', 'kept', PHP_INT_MAX, 0);
        self::assertSame([3_153_600_000], $client->ttls, 'An effectively unbounded TTL must stay within what Redis accepts.');
    }

    private function temporaryDirectory(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-cache-test-' . bin2hex(random_bytes(8));
        if (!mkdir($path, 0700)) {
            self::fail('Could not create isolated test directory.');
        }

        return $path;
    }

    private function removeTree(string $root): void
    {
        if (!is_dir($root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $path => $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            $entryPath = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entryPath);
            } else {
                @unlink($entryPath);
            }
        }
        @rmdir($root);
    }
}
