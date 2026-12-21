<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Lock;

use GouveaTech\Cache\Clock\SystemClock;
use GouveaTech\Cache\Contract\ClockInterface;
use GouveaTech\Cache\Contract\LockBackendInterface;
use GouveaTech\Cache\Exception\LockException;
use GouveaTech\Cache\LockCapabilities;
use Throwable;

final class LockManager
{
    private readonly OwnerIdGeneratorInterface $ownerIds;

    public function __construct(
        private readonly LockBackendInterface $backend,
        private readonly ClockInterface $clock = new SystemClock(),
        ?OwnerIdGeneratorInterface $ownerIds = null,
        private readonly int $maxNameBytes = 512,
        private readonly int $maxLeaseSeconds = 3_600,
        private readonly float $maxWaitSeconds = 30.0,
    ) {
        $this->ownerIds = $ownerIds ?? new RandomOwnerIdGenerator();
        if ($maxNameBytes < 1 || $maxNameBytes > 4_096 || $maxLeaseSeconds < 1 || $maxLeaseSeconds > 86_400
            || $maxWaitSeconds < 0.0 || $maxWaitSeconds > 300.0 || !is_finite($maxWaitSeconds)) {
            throw new LockException('Lock manager limits are invalid.');
        }
    }

    public function tryAcquire(string $name, int $leaseSeconds = 30): ?LockLease
    {
        return $this->acquire($name, 0.0, $leaseSeconds);
    }

    public function acquire(string $name, float $waitSeconds = 0.0, int $leaseSeconds = 30): ?LockLease
    {
        $this->assertName($name);
        if ($leaseSeconds < 1 || $leaseSeconds > $this->maxLeaseSeconds || !is_finite($waitSeconds) || $waitSeconds < 0.0 || $waitSeconds > $this->maxWaitSeconds) {
            throw new LockException('Lock timing limits are invalid.');
        }

        $storageName = hash('sha256', $name);
        $owner = $this->ownerIds->generate();
        if ($owner === '' || strlen($owner) > 128) {
            throw new LockException('Lock owner id is invalid.');
        }
        $deadline = hrtime(true) + (int) ($waitSeconds * 1_000_000_000);
        do {
            $now = $this->nowMilliseconds();
            $duration = $leaseSeconds * 1_000;
            if ($now > PHP_INT_MAX - $duration) {
                throw new LockException('Lock lease expiry is out of range.');
            }
            $expiresAt = $now + $duration;
            try {
                $acquired = $this->backend->tryAcquire($storageName, $owner, $now, $expiresAt);
                if ($acquired && $waitSeconds > 0.0 && hrtime(true) >= $deadline) {
                    if (!$this->backend->release($storageName, $owner)) {
                        throw new LockException('Late lock acquisition could not be confirmed as released.');
                    }

                    return null;
                }
                if ($acquired) {
                    return new LockLease($this->backend, $storageName, $owner, $expiresAt, $this->clock, $this->maxLeaseSeconds);
                }
            } catch (Throwable $exception) {
                if ($exception instanceof LockException) {
                    throw $exception;
                }
                throw new LockException('Lock backend is unavailable.', 0, $exception);
            }

            if ($waitSeconds <= 0.0 || hrtime(true) >= $deadline) {
                return null;
            }
            $remainingMicroseconds = (int) ceil(($deadline - hrtime(true)) / 1_000);
            usleep(max(1, min(10_000, $remainingMicroseconds)));
        } while (hrtime(true) < $deadline);

        return null;
    }

    public function capabilities(): LockCapabilities
    {
        return $this->backend->capabilities();
    }

    private function assertName(string $name): void
    {
        if ($name === '' || strlen($name) > $this->maxNameBytes || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new LockException('Lock name is invalid.');
        }
    }

    private function nowMilliseconds(): int
    {
        $seconds = $this->clock->now()->getTimestamp();
        if ($seconds > intdiv(PHP_INT_MAX, 1_000) || $seconds < intdiv(PHP_INT_MIN, 1_000)) {
            throw new LockException('Lock clock value is out of range.');
        }

        return $seconds * 1_000;
    }
}
