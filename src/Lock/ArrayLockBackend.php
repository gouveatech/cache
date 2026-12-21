<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Lock;

use GouveaTech\Cache\Contract\LockBackendInterface;
use GouveaTech\Cache\Exception\LockException;
use GouveaTech\Cache\LockCapabilities;

/** Process-local lock backend; it does not coordinate separate PHP processes. */
final class ArrayLockBackend implements LockBackendInterface
{
    /** @var array<string, array{owner: string, expiresAt: int}> */
    private array $leases = [];

    public function __construct(private readonly int $maxLocks = 10_000)
    {
        if ($maxLocks < 1) {
            throw new LockException('Array lock limit is invalid.');
        }
    }

    public function capabilities(): LockCapabilities
    {
        return new LockCapabilities(false, false, true, true, true);
    }

    public function tryAcquire(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool
    {
        $current = $this->leases[$name] ?? null;
        if ($current !== null && $current['expiresAt'] > $nowMilliseconds) {
            return false;
        }
        if ($current === null && count($this->leases) >= $this->maxLocks) {
            $this->pruneExpired($nowMilliseconds);
            if (count($this->leases) >= $this->maxLocks) {
                throw new LockException('Array lock capacity is exhausted.');
            }
        }
        $this->leases[$name] = ['owner' => $owner, 'expiresAt' => $expiresAtMilliseconds];

        return true;
    }

    public function renew(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool
    {
        $current = $this->leases[$name] ?? null;
        if ($current === null || $current['owner'] !== $owner || $current['expiresAt'] <= $nowMilliseconds) {
            return false;
        }
        $this->leases[$name]['expiresAt'] = $expiresAtMilliseconds;

        return true;
    }

    public function release(string $name, string $owner): bool
    {
        $current = $this->leases[$name] ?? null;
        if ($current === null || $current['owner'] !== $owner) {
            return false;
        }
        unset($this->leases[$name]);

        return true;
    }

    private function pruneExpired(int $nowMilliseconds): void
    {
        foreach ($this->leases as $name => $lease) {
            if ($lease['expiresAt'] <= $nowMilliseconds) {
                unset($this->leases[$name]);
            }
        }
    }
}
