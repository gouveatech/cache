<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Tests;

use DateTimeImmutable;
use GouveaTech\Cache\CacheNamespace;
use GouveaTech\Cache\CachePool;
use GouveaTech\Cache\Codec\AuthenticatedPhpCodec;
use GouveaTech\Cache\Codec\SafeValueCodec;
use GouveaTech\Cache\Contract\CacheStoreInterface;
use GouveaTech\Cache\DriverCapabilities;
use GouveaTech\Cache\Exception\InvalidCacheKeyException;
use GouveaTech\Cache\Psr16Cache;
use GouveaTech\Cache\Store\ArrayStore;
use GouveaTech\Cache\TaggableCacheItemInterface;
use GouveaTech\Cache\Tests\Support\FrozenClock;
use PHPUnit\Framework\TestCase;

final class CachePoolTest extends TestCase
{
    public function testPsr6RoundTripsNullFalseZeroBinaryAndArrays(): void
    {
        $pool = $this->pool();
        foreach ([null, false, 0, 0.0, "\x00\xFF", ['zero' => 0, 7 => false]] as $index => $value) {
            $item = $pool->getItem('value.' . $index)->set($value);
            self::assertTrue($pool->save($item));
            $loaded = $pool->getItem('value.' . $index);
            self::assertTrue($loaded->isHit());
            self::assertSame($value, $loaded->get());
        }
    }

    public function testTtlZeroNegativeAndClockBasedExpirationAreMisses(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        $pool = $this->pool($clock);
        self::assertTrue($pool->save($pool->getItem('zero')->set('gone')->expiresAfter(0)));
        self::assertFalse($pool->getItem('zero')->isHit());
        self::assertTrue($pool->save($pool->getItem('negative')->set('gone')->expiresAfter(-1)));
        self::assertFalse($pool->hasItem('negative'));

        self::assertTrue($pool->save($pool->getItem('short')->set('value')->expiresAfter(2)));
        self::assertTrue($pool->hasItem('short'));
        $clock->advanceSeconds(2);
        self::assertFalse($pool->hasItem('short'));
    }

    public function testDeferredItemsAreVisibleAndCommitPersistsThem(): void
    {
        $pool = $this->pool();
        $item = $pool->getItem('later')->set('deferred');
        self::assertTrue($pool->saveDeferred($item));
        self::assertSame('deferred', $pool->getItem('later')->get());
        self::assertTrue($pool->getItem('later')->isHit());
        self::assertTrue($pool->commit());
        self::assertSame('deferred', $pool->getItem('later')->get());
    }

    public function testClearDropsOutstandingDeferredWrites(): void
    {
        $pool = $this->pool();
        self::assertTrue($pool->saveDeferred($pool->getItem('pending')->set('never-persist')));
        self::assertTrue($pool->clear());
        self::assertTrue($pool->commit());
        self::assertFalse($pool->hasItem('pending'));
    }

    public function testDeleteItemRemovesStoredEntry(): void
    {
        $pool = $this->pool();
        self::assertTrue($pool->save($pool->getItem('delete-me')->set('value')));
        self::assertTrue($pool->deleteItem('delete-me'));
        self::assertFalse($pool->hasItem('delete-me'));
    }

    public function testNamespacesAndTagsInvalidateOnlyMatchingEntries(): void
    {
        $store = new ArrayStore();
        $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        $tenantA = new CachePool($store, new SafeValueCodec(), $clock, CacheNamespace::tenant('a/1'));
        $tenantB = new CachePool($store, new SafeValueCodec(), $clock, CacheNamespace::tenant('b/1'));
        $profileA = $tenantA->getItem('profile');
        if (!$profileA instanceof TaggableCacheItemInterface) {
            self::fail('Cache pool item does not expose tag support.');
        }
        $profileA->set('A')->tag('users');
        $tenantA->save($profileA);
        $tenantA->save($tenantA->getItem('settings')->set('A settings'));
        $profileB = $tenantB->getItem('profile');
        if (!$profileB instanceof TaggableCacheItemInterface) {
            self::fail('Cache pool item does not expose tag support.');
        }
        $profileB->set('B')->tag('users');
        $tenantB->save($profileB);

        $tenantA->invalidateTag('users');
        self::assertFalse($tenantA->hasItem('profile'));
        self::assertSame('A settings', $tenantA->getItem('settings')->get());
        self::assertSame('B', $tenantB->getItem('profile')->get());
        $tenantA->clear();
        self::assertFalse($tenantA->hasItem('settings'));
        self::assertSame('B', $tenantB->getItem('profile')->get());
    }

    public function testPsr16MultipleOperationsAndNullDefaultSemantics(): void
    {
        $cache = new Psr16Cache($this->pool());
        self::assertTrue($cache->setMultiple(['nil' => null, 'flag' => false, 'count' => 0], 20));
        $multiple = [];
        foreach ($cache->getMultiple(['nil', 'missing', 'flag', 'count'], 'fallback') as $key => $value) {
            $multiple[$key] = $value;
        }
        self::assertSame(['nil' => null, 'missing' => 'fallback', 'flag' => false, 'count' => 0], $multiple);
        self::assertTrue($cache->has('nil'));
        self::assertTrue($cache->deleteMultiple(['nil', 'flag']));
        self::assertFalse($cache->has('nil'));
        self::assertSame('fallback', $cache->get('nil', 'fallback'));
    }

    public function testPsr16MultipleSaveDoesNotCommitUnrelatedPsr6DeferredItems(): void
    {
        $store = new ArrayStore();
        $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        $pool = new CachePool($store, new SafeValueCodec(), $clock);
        $observer = new CachePool($store, new SafeValueCodec(), $clock);
        self::assertTrue($pool->saveDeferred($pool->getItem('unrelated')->set('pending')));
        $cache = new Psr16Cache($pool);
        self::assertTrue($cache->setMultiple(['immediate' => 'saved']));
        self::assertFalse($observer->hasItem('unrelated'), 'A PSR-16 write must not persist unrelated deferred items.');
        self::assertTrue($pool->saveDeferred($pool->getItem('unrelated')->set('replacement')));
        self::assertSame('replacement', $pool->getItem('unrelated')->get());
        self::assertTrue($pool->commit());
        self::assertSame('saved', $cache->get('immediate'));
    }

    public function testMultipleOperationsPreserveNumericLookingStringKeys(): void
    {
        $pool = $this->pool();
        $pool->save($pool->getItem('1')->set('one'));
        $pool->save($pool->getItem('2')->set('two'));
        $poolItems = $pool->getItems(['1', '2']);
        $observedPoolKeys = [];
        foreach ($poolItems as $key => $item) {
            $observedPoolKeys[] = [$key, $item->get()];
        }
        self::assertSame([['1', 'one'], ['2', 'two']], $observedPoolKeys);

        $cache = new Psr16Cache($pool);
        self::assertTrue($cache->setMultiple(['3' => 'three']));
        self::assertSame('three', $cache->get('3'));
        $observedSimpleKeys = [];
        foreach ($cache->getMultiple(['1', '2']) as $key => $value) {
            $observedSimpleKeys[] = [$key, $value];
        }
        self::assertSame([['1', 'one'], ['2', 'two']], $observedSimpleKeys);
    }

    public function testItemCannotCrossPoolBoundaryAfterTheOriginalPoolIsReleased(): void
    {
        $store = new ArrayStore();
        $ownerPool = new CachePool($store, new SafeValueCodec(), namespace: CacheNamespace::tenant('tenant-a'));
        $item = $ownerPool->getItem('profile')->set('tenant-a-value');
        unset($ownerPool);

        $acceptedByAnotherPool = false;
        for ($attempt = 0; $attempt < 10_000; ++$attempt) {
            $otherPool = new CachePool($store, new SafeValueCodec(), namespace: CacheNamespace::tenant('tenant-b'));
            if ($otherPool->save($item)) {
                $acceptedByAnotherPool = true;
                break;
            }
        }

        self::assertFalse($acceptedByAnotherPool, 'A cache item must remain bound to the pool that created it.');
    }

    public function testDefaultStoreLimitIncludesTheEncodedCacheEnvelope(): void
    {
        $pool = $this->pool();
        $value = str_repeat('x', 700_000);

        self::assertTrue($pool->save($pool->getItem('large')->set($value)));
        self::assertSame($value, $pool->getItem('large')->get());
    }

    public function testInvalidKeysAreRejectedByBothPsrAdapters(): void
    {
        $pool = $this->pool();
        foreach (['', 'a/b', 'a{b}', 'contains space', "bad\x7Fkey", str_repeat('x', 513)] as $key) {
            try {
                $pool->getItem($key);
                self::fail('Expected invalid PSR-6 key to be rejected.');
            } catch (InvalidCacheKeyException $exception) {
                self::assertSame('Cache key is invalid.', $exception->getMessage());
            }
        }
        $simple = new Psr16Cache($pool);
        try {
            $simple->get('bad:key');
            self::fail('Expected invalid PSR-16 key to be rejected.');
        } catch (InvalidCacheKeyException $exception) {
            self::assertSame('Cache key is invalid.', $exception->getMessage());
        }
    }

    public function testStorageFailureIsNotConvertedToCacheMiss(): void
    {
        $store = new class implements CacheStoreInterface {
            public function capabilities(): DriverCapabilities
            {
                return new DriverCapabilities(false, false, false, false);
            }

            public function fetch(string $key, int $now): ?string
            {
                throw new \RuntimeException('private backend details');
            }

            public function put(string $key, string $value, ?int $expiresAt, int $now): void
            {
            }

            public function delete(string $key): void
            {
            }

            public function deleteIfValue(string $key, string $expected): bool
            {
                return false;
            }

            public function version(string $key): int
            {
                return 0;
            }

            public function incrementVersion(string $key): int
            {
                return 1;
            }
        };
        $pool = new CachePool($store, new SafeValueCodec());
        try {
            $pool->getItem('safe');
            self::fail('Storage failure must propagate as the library cache exception.');
        } catch (\GouveaTech\Cache\Exception\CacheException $exception) {
            self::assertSame('Cache storage operation failed.', $exception->getMessage());
            self::assertSame('private backend details', $exception->getPrevious()?->getMessage());
        }
    }

    public function testAuthenticatedCodecSupportsSerializableObjects(): void
    {
        $pool = new CachePool(new ArrayStore(), new AuthenticatedPhpCodec(str_repeat('k', 32)));
        $value = (object) ['name' => 'sample', 'values' => [1, false]];
        $pool->save($pool->getItem('object')->set($value));
        self::assertEquals($value, $pool->getItem('object')->get());
    }

    public function testDeferredItemIsAHitUntilItExpiresAndTheReturnedItemIsDetached(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        $pool = $this->pool($clock);
        self::assertTrue($pool->saveDeferred($pool->getItem('queued')->set('first')->expiresAfter(5)));
        self::assertTrue($pool->hasItem('queued'));
        $snapshot = $pool->getItem('queued');
        self::assertTrue($snapshot->isHit());
        self::assertSame('first', $snapshot->get());

        $snapshot->set('unsaved');
        self::assertSame('first', $pool->getItem('queued')->get(), 'Changing a returned snapshot must not alter the queued write.');

        $clock->advanceSeconds(5);
        self::assertFalse($pool->hasItem('queued'));
        $missing = $pool->getItem('queued');
        self::assertFalse($missing->isHit());
        self::assertNull($missing->get());
    }

    public function testDeferredItemsAreCommittedWhenThePoolIsReleased(): void
    {
        $store = new ArrayStore();
        $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        $pool = new CachePool($store, new SafeValueCodec(), $clock);
        self::assertTrue($pool->saveDeferred($pool->getItem('released')->set('kept')));
        unset($pool);

        $next = new CachePool($store, new SafeValueCodec(), $clock);
        self::assertTrue($next->getItem('released')->isHit());
        self::assertSame('kept', $next->getItem('released')->get());
    }

    public function testReplacingAValueDoesNotInheritTheTagsOrExpiryOfTheOldValue(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        $pool = $this->pool($clock);
        $first = $pool->getItem('profile');
        if (!$first instanceof TaggableCacheItemInterface) {
            self::fail('Cache pool item does not expose tag support.');
        }
        $first->set('old')->expiresAfter(10)->tag('users');
        self::assertTrue($pool->save($first));

        $replacement = $pool->getItem('profile');
        $replacement->set('new');
        self::assertTrue($pool->save($replacement));
        $clock->advanceSeconds(60);
        $pool->invalidateTag('users');
        self::assertSame('new', $pool->getItem('profile')->get(), 'A replacement keeps neither the old expiry nor the old tags.');

        $explicit = $pool->getItem('profile');
        if (!$explicit instanceof TaggableCacheItemInterface) {
            self::fail('Cache pool item does not expose tag support.');
        }
        $explicit->tag('reports')->set('tagged')->expiresAfter(30);
        self::assertTrue($pool->save($explicit));
        $pool->invalidateTag('reports');
        self::assertFalse($pool->hasItem('profile'), 'Tags and expiry applied explicitly to the replacement are honoured.');
    }

    public function testResavingAnUnchangedHitKeepsItsMetadata(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        $pool = $this->pool($clock);
        $item = $pool->getItem('stable');
        if (!$item instanceof TaggableCacheItemInterface) {
            self::fail('Cache pool item does not expose tag support.');
        }
        $item->set('value')->expiresAfter(10)->tag('keep');
        self::assertTrue($pool->save($item));
        $hit = $pool->getItem('stable');
        self::assertTrue($pool->save($hit));
        $pool->invalidateTag('keep');
        self::assertFalse($pool->hasItem('stable'));
    }

    public function testPsr16SetDoesNotKeepTagsFromAnEarlierPsr6Write(): void
    {
        $pool = $this->pool();
        $item = $pool->getItem('shared');
        if (!$item instanceof TaggableCacheItemInterface) {
            self::fail('Cache pool item does not expose tag support.');
        }
        $item->set('tagged')->tag('group');
        self::assertTrue($pool->save($item));
        $cache = new Psr16Cache($pool);
        self::assertTrue($cache->set('shared', 'plain'));
        $pool->invalidateTag('group');
        self::assertSame('plain', $cache->get('shared'));
    }

    private function pool(?FrozenClock $clock = null): CachePool
    {
        return new CachePool(new ArrayStore(), new SafeValueCodec(), $clock ?? new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z')));
    }
}
