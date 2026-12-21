<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Store;

use GouveaTech\Cache\Contract\CacheStoreInterface;
use GouveaTech\Cache\DriverCapabilities;
use GouveaTech\Cache\Exception\CacheException;

final class ArrayStore implements CacheStoreInterface
{
    /** @var array<string, array{value: string, expiresAt: ?int}> */
    private array $entries = [];

    /** @var array<string, int> */
    private array $versions = [];

    private int $storedBytes = 0;

    public function __construct(
        private readonly int $maxEntries = 10_000,
        private readonly int $maxValueBytes = 2_097_152,
        private readonly int $maxVersionKeys = 10_000,
        private readonly int $maxTotalBytes = 67_108_864,
    ) {
        if ($maxEntries < 1 || $maxEntries > 1_000_000 || $maxValueBytes < 128 || $maxValueBytes > 67_108_864
            || $maxVersionKeys < 1 || $maxVersionKeys > 1_000_000 || $maxTotalBytes < $maxValueBytes || $maxTotalBytes > 1_073_741_824) {
            throw new CacheException('Array store limits are invalid.');
        }
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities(false, false, false, true);
    }

    public function fetch(string $key, int $now): ?string
    {
        $entry = $this->entries[$key] ?? null;
        if ($entry === null) {
            return null;
        }
        if ($entry['expiresAt'] !== null && $entry['expiresAt'] <= $now) {
            unset($this->entries[$key]);
            $this->storedBytes -= strlen($entry['value']);

            return null;
        }

        return $entry['value'];
    }

    public function put(string $key, string $value, ?int $expiresAt, int $now): void
    {
        $length = strlen($value);
        if ($length > $this->maxValueBytes || $length > $this->maxTotalBytes) {
            throw new CacheException('Cache value exceeds the configured size limit.');
        }
        if (isset($this->entries[$key])) {
            $this->storedBytes -= strlen($this->entries[$key]['value']);
            unset($this->entries[$key]);
        }
        while (count($this->entries) >= $this->maxEntries || $this->storedBytes + $length > $this->maxTotalBytes) {
            $oldestKey = array_key_first($this->entries);
            if ($oldestKey === null) {
                throw new CacheException('Array store capacity is exhausted.');
            }
            $this->storedBytes -= strlen($this->entries[$oldestKey]['value']);
            unset($this->entries[$oldestKey]);
        }
        $this->entries[$key] = ['value' => $value, 'expiresAt' => $expiresAt];
        $this->storedBytes += $length;
    }

    public function delete(string $key): void
    {
        if (isset($this->entries[$key])) {
            $this->storedBytes -= strlen($this->entries[$key]['value']);
        }
        unset($this->entries[$key]);
    }

    public function deleteIfValue(string $key, string $expected): bool
    {
        if (($this->entries[$key]['value'] ?? null) !== $expected) {
            return false;
        }

        $this->storedBytes -= strlen($this->entries[$key]['value']);
        unset($this->entries[$key]);

        return true;
    }

    public function version(string $key): int
    {
        return $this->versions[$key] ?? 0;
    }

    public function incrementVersion(string $key): int
    {
        if (!array_key_exists($key, $this->versions) && count($this->versions) >= $this->maxVersionKeys) {
            throw new CacheException('Version metadata limit reached.');
        }
        $current = $this->versions[$key] ?? 0;
        if ($current === PHP_INT_MAX) {
            throw new CacheException('Cache version counter is exhausted.');
        }

        return $this->versions[$key] = $current + 1;
    }

}
