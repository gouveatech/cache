<?php

declare(strict_types=1);

namespace GouveaTech\Cache;

use GouveaTech\Cache\Clock\SystemClock;
use GouveaTech\Cache\Contract\CacheStoreInterface;
use GouveaTech\Cache\Contract\ClockInterface;
use GouveaTech\Cache\Contract\ValueCodecInterface;
use GouveaTech\Cache\Exception\CacheException;
use GouveaTech\Cache\Exception\InvalidCacheKeyException;
use GouveaTech\Cache\Support\KeyedIterable;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Throwable;

final class CachePool implements CacheItemPoolInterface
{
    /** @var array<string, CacheItem> */
    private array $deferred = [];

    private readonly object $poolIdentity;

    private readonly CacheNamespace $namespace;

    public function __construct(
        private readonly CacheStoreInterface $store,
        private readonly ValueCodecInterface $codec,
        private readonly ClockInterface $clock = new SystemClock(),
        CacheNamespace|string $namespace = 'default',
        private readonly int $maxKeyBytes = 512,
        private readonly int $maxBatchItems = 1_000,
    ) {
        if ($maxKeyBytes < 1 || $maxKeyBytes > 4_096 || $maxBatchItems < 1 || $maxBatchItems > 10_000) {
            throw new CacheException('Cache pool limits are invalid.');
        }
        $this->namespace = is_string($namespace) ? CacheNamespace::named($namespace) : $namespace;
        $this->poolIdentity = new \stdClass();
    }

    public function getItem(string $key): CacheItemInterface
    {
        $this->assertKey($key);
        if (isset($this->deferred[$key])) {
            return $this->deferredItem($key, $this->deferred[$key]);
        }
        $storageKey = $this->itemStorageKey($key);
        $now = $this->clock->now()->getTimestamp();
        $raw = $this->storeCall(fn (): ?string => $this->store->fetch($storageKey, $now));
        if ($raw === null) {
            return $this->newItem($key, false, null, null, []);
        }
        if (!is_string($raw)) {
            throw new CacheException('Cache storage returned an invalid entry.');
        }

        try {
            $envelope = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $this->corruptEntryMiss($key, $storageKey, $raw);
        }
        if (!$this->validEnvelope($envelope)) {
            return $this->corruptEntryMiss($key, $storageKey, $raw);
        }
        if ($envelope['expiresAt'] !== null && $envelope['expiresAt'] <= $now) {
            return $this->corruptEntryMiss($key, $storageKey, $raw);
        }
        if ($envelope['namespaceVersion'] !== $this->version($this->namespaceVersionKey())) {
            return $this->newItem($key, false, null, null, []);
        }
        foreach ($envelope['tagVersions'] as $tag => $version) {
            if ($version !== $this->version($this->tagVersionKey($tag))) {
                return $this->newItem($key, false, null, null, []);
            }
        }
        $encodedValue = base64_decode($envelope['value'], true);
        if ($encodedValue === false) {
            return $this->corruptEntryMiss($key, $storageKey, $raw);
        }
        try {
            $value = $this->codec->decode($encodedValue);
        } catch (Throwable) {
            return $this->corruptEntryMiss($key, $storageKey, $raw);
        }

        return $this->newItem($key, true, $value, $envelope['expiresAt'], array_keys($envelope['tagVersions']));
    }

    /** @param array<mixed> $keys
     *  @return iterable<string, CacheItemInterface>
     */
    public function getItems(array $keys = []): iterable
    {
        if (count($keys) > $this->maxBatchItems) {
            throw new InvalidCacheKeyException('Cache batch exceeds the configured item limit.');
        }
        $items = [];
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new InvalidCacheKeyException('Cache keys must be strings.');
            }
            $items[] = [$key, $this->getItem($key)];
        }

        return new KeyedIterable($items);
    }

    public function hasItem(string $key): bool
    {
        return $this->getItem($key)->isHit();
    }

    public function clear(): bool
    {
        $this->storeCall(fn (): int => $this->store->incrementVersion($this->namespaceVersionKey()));
        $this->deferred = [];

        return true;
    }

    public function deleteItem(string $key): bool
    {
        $this->assertKey($key);
        $this->storeCall(function () use ($key): void {
            $this->store->delete($this->itemStorageKey($key));
        });
        unset($this->deferred[$key]);

        return true;
    }

    /** @param array<mixed> $keys */
    public function deleteItems(array $keys): bool
    {
        if (count($keys) > $this->maxBatchItems) {
            throw new InvalidCacheKeyException('Cache batch exceeds the configured item limit.');
        }
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new InvalidCacheKeyException('Cache keys must be strings.');
            }
            $this->assertKey($key);
        }
        foreach ($keys as $key) {
            $this->deleteItem($key);
        }

        return true;
    }

    public function save(CacheItemInterface $item): bool
    {
        if (!$item instanceof CacheItem || $item->poolIdentity() !== $this->poolIdentity || !$item->hasValue()) {
            return false;
        }
        $key = $item->getKey();
        $this->assertKey($key);
        $expiresAt = $item->expirationTimestamp();
        if ($expiresAt !== null && $expiresAt <= $this->clock->now()->getTimestamp()) {
            $this->deleteItem($key);

            return true;
        }
        if (count($item->tags()) > 64) {
            throw new InvalidCacheKeyException('Cache item exceeds the tag limit.');
        }

        try {
            $encodedValue = $this->codec->encode($item->storedValue());
            $tagVersions = [];
            foreach ($item->tags() as $tag) {
                $tagVersions[$tag] = $this->version($this->tagVersionKey($tag));
            }
            $envelope = json_encode([
                'format' => 1,
                'namespaceVersion' => $this->version($this->namespaceVersionKey()),
                'tagVersions' => $tagVersions,
                'expiresAt' => $expiresAt,
                'value' => base64_encode($encodedValue),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $this->store->put($this->itemStorageKey($key), $envelope, $expiresAt, $this->clock->now()->getTimestamp());
        } catch (Throwable $exception) {
            throw new CacheException('Cache storage operation failed.', 0, $exception);
        }

        unset($this->deferred[$key]);

        return true;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        if (!$item instanceof CacheItem || $item->poolIdentity() !== $this->poolIdentity || !$item->hasValue()) {
            return false;
        }
        $this->assertKey($item->getKey());
        if (!isset($this->deferred[$item->getKey()]) && count($this->deferred) >= $this->maxBatchItems) {
            return false;
        }
        $this->deferred[$item->getKey()] = $item;

        return true;
    }

    public function commit(): bool
    {
        foreach ($this->deferred as $key => $item) {
            if (!$this->save($item)) {
                return false;
            }
            unset($this->deferred[$key]);
        }

        return true;
    }

    /**
     * Pending deferred writes are persisted when the pool is released, as PSR-6 pools are expected to do. A failure
     * here cannot be reported to a caller, so callers that need the outcome must call commit() themselves.
     */
    public function __destruct()
    {
        if ($this->deferred === []) {
            return;
        }
        try {
            $this->commit();
        } catch (Throwable) {
            // Destructors cannot report failures; explicit commit() is the observable path.
        }
    }

    public function invalidateTag(string $tag): void
    {
        $this->assertTag($tag);
        $this->storeCall(fn (): int => $this->store->incrementVersion($this->tagVersionKey($tag)));
    }

    public function withNamespace(CacheNamespace|string $namespace): self
    {
        return new self($this->store, $this->codec, $this->clock, $namespace, $this->maxKeyBytes, $this->maxBatchItems);
    }

    public function namespace(): CacheNamespace
    {
        return $this->namespace;
    }

    public function storeCapabilities(): DriverCapabilities
    {
        return $this->store->capabilities();
    }

    /** A pending deferred write is visible as a hit until it expires; the returned item is a detached snapshot. */
    private function deferredItem(string $key, CacheItem $deferred): CacheItem
    {
        $expiresAt = $deferred->expirationTimestamp();
        if ($expiresAt !== null && $expiresAt <= $this->clock->now()->getTimestamp()) {
            return $this->newItem($key, false, null, null, []);
        }

        return $this->newItem($key, true, $deferred->storedValue(), $expiresAt, $deferred->tags());
    }

    /** @param list<string> $tags */
    private function newItem(string $key, bool $hit, mixed $value, ?int $expiresAt, array $tags): CacheItem
    {
        return new CacheItem($key, $hit, $value, $expiresAt, $tags, $this->poolIdentity, $this->clock);
    }

    private function assertKey(string $key): void
    {
        if ($key === '' || strlen($key) > $this->maxKeyBytes || preg_match('/[\x00-\x20\x7F{}()\/\\\\@:]/', $key) === 1) {
            throw new InvalidCacheKeyException('Cache key is invalid.');
        }
    }

    private function assertTag(string $tag): void
    {
        if (strlen($tag) > 128 || preg_match('/\A[A-Za-z_][A-Za-z0-9_.:-]*\z/D', $tag) !== 1) {
            throw new InvalidCacheKeyException('Cache tag is invalid.');
        }
    }

    private function itemStorageKey(string $key): string
    {
        return 'item:' . hash('sha256', $this->namespace->value . "\0" . $key);
    }

    private function namespaceVersionKey(): string
    {
        return 'namespace:' . hash('sha256', $this->namespace->value);
    }

    private function tagVersionKey(string $tag): string
    {
        return 'tag:' . hash('sha256', $this->namespace->value . "\0" . $tag);
    }

    private function version(string $key): int
    {
        $version = $this->storeCall(fn (): int => $this->store->version($key));
        if (!is_int($version) || $version < 0) {
            throw new CacheException('Cache storage returned invalid version metadata.');
        }

        return $version;
    }

    /** @phpstan-assert-if-true array{format: 1, namespaceVersion: int, tagVersions: array<string, int>, value: string, expiresAt: int|null} $envelope */
    private function validEnvelope(mixed $envelope): bool
    {
        if (!is_array($envelope) || ($envelope['format'] ?? null) !== 1
            || !is_int($envelope['namespaceVersion'] ?? null)
            || !is_array($envelope['tagVersions'] ?? null)
            || !is_string($envelope['value'] ?? null)
            || (!is_int($envelope['expiresAt'] ?? null) && ($envelope['expiresAt'] ?? null) !== null)) {
            return false;
        }
        foreach ($envelope['tagVersions'] as $tag => $version) {
            if (!is_string($tag) || !is_int($version) || strlen($tag) > 128) {
                return false;
            }
        }

        return count($envelope['tagVersions']) <= 64;
    }

    private function corruptEntryMiss(string $key, string $storageKey, string $raw): CacheItem
    {
        $this->storeCall(fn (): bool => $this->store->deleteIfValue($storageKey, $raw));

        return $this->newItem($key, false, null, null, []);
    }

    /** @param callable(): mixed $operation */
    private function storeCall(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (Throwable $exception) {
            if ($exception instanceof InvalidCacheKeyException || $exception instanceof CacheException) {
                throw $exception;
            }

            throw new CacheException('Cache storage operation failed.', 0, $exception);
        }
    }
}
