<?php

declare(strict_types=1);

namespace GouveaTech\Cache;

use DateInterval;
use DateTimeInterface;
use GouveaTech\Cache\Contract\ClockInterface;
use GouveaTech\Cache\Exception\InvalidCacheKeyException;

final class CacheItem implements TaggableCacheItemInterface
{
    /** @var array<string, true> */
    private array $tags = [];

    private bool $valueSet;

    /** @param list<string> $tags */
    public function __construct(
        private readonly string $key,
        private readonly bool $hit,
        private mixed $value,
        private ?int $expiresAt,
        array $tags,
        private readonly object $poolIdentity,
        private readonly ClockInterface $clock,
    ) {
        $this->valueSet = $hit;
        foreach ($tags as $tag) {
            $this->assertTag($tag);
            $this->tags[$tag] = true;
        }
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function get(): mixed
    {
        return $this->value;
    }

    public function isHit(): bool
    {
        return $this->hit;
    }

    public function set(mixed $value): static
    {
        $this->value = $value;
        $this->valueSet = true;

        return $this;
    }

    public function expiresAt(?DateTimeInterface $expiration): static
    {
        $this->expiresAt = $expiration?->getTimestamp();

        return $this;
    }

    public function expiresAfter(DateInterval|int|null $time): static
    {
        if ($time === null) {
            $this->expiresAt = null;

            return $this;
        }

        if ($time instanceof DateInterval) {
            $this->expiresAt = $this->clock->now()->add($time)->getTimestamp();

            return $this;
        }

        $now = $this->clock->now()->getTimestamp();
        if ($time > 0 && $now > PHP_INT_MAX - $time) {
            $this->expiresAt = PHP_INT_MAX;
        } elseif ($time < 0 && $now < PHP_INT_MIN - $time) {
            $this->expiresAt = PHP_INT_MIN;
        } else {
            $this->expiresAt = $now + $time;
        }

        return $this;
    }

    public function tag(string ...$tags): static
    {
        foreach ($tags as $tag) {
            $this->assertTag($tag);
            $this->tags[$tag] = true;
        }

        return $this;
    }

    /** @internal */
    public function poolIdentity(): object
    {
        return $this->poolIdentity;
    }

    /** @internal */
    public function hasValue(): bool
    {
        return $this->valueSet;
    }

    /** @internal */
    public function storedValue(): mixed
    {
        return $this->value;
    }

    /** @internal */
    public function expirationTimestamp(): ?int
    {
        return $this->expiresAt;
    }

    /** @return list<string> */
    public function tags(): array
    {
        return array_keys($this->tags);
    }

    private function assertTag(string $tag): void
    {
        if (strlen($tag) > 128 || preg_match('/\A[A-Za-z_][A-Za-z0-9_.:-]*\z/D', $tag) !== 1) {
            throw new InvalidCacheKeyException('Cache tag is invalid.');
        }
        if (count($this->tags) >= 64 && !isset($this->tags[$tag])) {
            throw new InvalidCacheKeyException('Cache item exceeds the tag limit.');
        }
    }
}
