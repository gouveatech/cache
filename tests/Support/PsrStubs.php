<?php

declare(strict_types=1);

namespace Psr\Cache;

use DateInterval;
use DateTimeInterface;

if (!interface_exists(CacheException::class, false)) {
    interface CacheException
    {
    }
}

if (!interface_exists(InvalidArgumentException::class, false)) {
    interface InvalidArgumentException extends CacheException
    {
    }
}

if (!interface_exists(CacheItemInterface::class, false)) {
    interface CacheItemInterface
    {
        public function getKey(): string;

        public function get(): mixed;

        public function isHit(): bool;

        public function set(mixed $value): static;

        public function expiresAt(?DateTimeInterface $expiration): static;

        public function expiresAfter(DateInterval|int|null $time): static;
    }
}

if (!interface_exists(CacheItemPoolInterface::class, false)) {
    interface CacheItemPoolInterface
    {
        public function getItem(string $key): CacheItemInterface;

        /** @param list<string> $keys
         *  @return iterable<string, CacheItemInterface>
         */
        public function getItems(array $keys = []): iterable;

        public function hasItem(string $key): bool;

        public function clear(): bool;

        public function deleteItem(string $key): bool;

        /** @param list<string> $keys */
        public function deleteItems(array $keys): bool;

        public function save(CacheItemInterface $item): bool;

        public function saveDeferred(CacheItemInterface $item): bool;

        public function commit(): bool;
    }
}

namespace Psr\SimpleCache;

use DateInterval;

if (!interface_exists(CacheException::class, false)) {
    interface CacheException
    {
    }
}

if (!interface_exists(InvalidArgumentException::class, false)) {
    interface InvalidArgumentException extends CacheException
    {
    }
}

if (!interface_exists(CacheInterface::class, false)) {
    interface CacheInterface
    {
        public function get(string $key, mixed $default = null): mixed;

        public function set(string $key, mixed $value, DateInterval|int|null $ttl = null): bool;

        public function delete(string $key): bool;

        public function clear(): bool;

        /** @param iterable<mixed> $keys
         *  @return iterable<array-key, mixed>
         */
        public function getMultiple(iterable $keys, mixed $default = null): iterable;

        /** @param iterable<mixed, mixed> $values */
        public function setMultiple(iterable $values, DateInterval|int|null $ttl = null): bool;

        /** @param iterable<mixed> $keys */
        public function deleteMultiple(iterable $keys): bool;

        public function has(string $key): bool;
    }
}
