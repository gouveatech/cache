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

    /** @var array<string, true> Tags and expiry stored with a hit; they describe the old value only. */
    private array $inheritedTags = [];

    private ?int $inheritedExpiresAt;

    private bool $expiryExplicit = false;

    private bool $valueReplaced = false;

    private bool $valueSet;

    private ?int $expiresAt;

    /** @param list<string> $tags */
    public function __construct(
        private readonly string $key,
        private readonly bool $hit,
        private mixed $value,
        ?int $expiresAt,
        array $tags,
        private readonly object $poolIdentity,
        private readonly ClockInterface $clock,
    ) {
        $this->valueSet = $hit;
        $this->inheritedExpiresAt = $expiresAt;
        $this->expiresAt = $expiresAt;
        foreach ($tags as $tag) {
            $this->assertTag($tag);
            $this->inheritedTags[$tag] = true;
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
        // A replacement value is a new entry: the expiry and tags of the value it replaces are not carried over.
        $this->valueReplaced = true;

        return $this;
    }

    public function expiresAt(?DateTimeInterface $expiration): static
    {
        $this->expiresAt = $expiration?->getTimestamp();
        $this->expiryExplicit = true;

        return $this;
    }

    public function expiresAfter(DateInterval|int|null $time): static
    {
        $this->expiryExplicit = true;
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
        if ($this->expiryExplicit) {
            return $this->expiresAt;
        }

        return $this->valueReplaced ? null : $this->inheritedExpiresAt;
    }

    /** @return list<string> */
    public function tags(): array
    {
        return array_keys($this->effectiveTags());
    }

    /** @return array<string, true> */
    private function effectiveTags(): array
    {
        return $this->valueReplaced ? $this->tags : $this->tags + $this->inheritedTags;
    }

    private function assertTag(string $tag): void
    {
        if (strlen($tag) > 128 || preg_match('/\A[A-Za-z_][A-Za-z0-9_.:-]*\z/D', $tag) !== 1) {
            throw new InvalidCacheKeyException('Cache tag is invalid.');
        }
        $current = $this->effectiveTags();
        if (count($current) >= 64 && !isset($current[$tag])) {
            throw new InvalidCacheKeyException('Cache item exceeds the tag limit.');
        }
    }
}
