<?php

declare(strict_types=1);

namespace GouveaTech\Cache;

use DateInterval;
use GouveaTech\Cache\Exception\InvalidCacheKeyException;
use GouveaTech\Cache\Support\KeyedIterable;
use Psr\SimpleCache\CacheInterface;

final class Psr16Cache implements CacheInterface
{
    public function __construct(private readonly CachePool $pool)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $item = $this->pool->getItem($key);

        return $item->isHit() ? $item->get() : $default;
    }

    public function set(string $key, mixed $value, DateInterval|int|null $ttl = null): bool
    {
        $item = $this->pool->getItem($key);
        $item->set($value)->expiresAfter($ttl);

        return $this->pool->save($item);
    }

    public function delete(string $key): bool
    {
        return $this->pool->deleteItem($key);
    }

    public function clear(): bool
    {
        return $this->pool->clear();
    }

    /** @param iterable<mixed> $keys
     *  @return iterable<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $result = [];
        $count = 0;
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new InvalidCacheKeyException('Cache keys must be strings.');
            }
            if (++$count > 1_000) {
                throw new InvalidCacheKeyException('Cache batch exceeds the configured item limit.');
            }
            $item = $this->pool->getItem($key);
            $result[] = [$key, $item->isHit() ? $item->get() : $default];
        }

        return new KeyedIterable($result);
    }

    /** @param iterable<mixed, mixed> $values */
    public function setMultiple(iterable $values, DateInterval|int|null $ttl = null): bool
    {
        $items = [];
        foreach ($values as $key => $value) {
            if (is_int($key)) {
                $key = (string) $key;
            }
            if (!is_string($key)) {
                throw new InvalidCacheKeyException('Cache keys must be strings.');
            }
            if (count($items) >= 1_000) {
                throw new InvalidCacheKeyException('Cache batch exceeds the configured item limit.');
            }
            $item = $this->pool->getItem($key);
            $item->set($value)->expiresAfter($ttl);
            $items[] = $item;
        }
        foreach ($items as $item) {
            if (!$this->pool->save($item)) {
                return false;
            }
        }

        return true;
    }

    /** @param iterable<mixed> $keys */
    public function deleteMultiple(iterable $keys): bool
    {
        $validated = [];
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new InvalidCacheKeyException('Cache keys must be strings.');
            }
            if (count($validated) >= 1_000) {
                throw new InvalidCacheKeyException('Cache batch exceeds the configured item limit.');
            }
            $validated[] = $key;
        }

        return $this->pool->deleteItems($validated);
    }

    public function has(string $key): bool
    {
        return $this->pool->hasItem($key);
    }
}
