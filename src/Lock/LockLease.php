<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Lock;

use GouveaTech\Cache\Contract\ClockInterface;
use GouveaTech\Cache\Contract\LockBackendInterface;
use GouveaTech\Cache\Exception\LockException;
use Throwable;

final class LockLease
{
    private bool $released = false;

    public function __construct(
        private readonly LockBackendInterface $backend,
        private readonly string $name,
        private readonly string $owner,
        private int $expiresAtMilliseconds,
        private readonly ClockInterface $clock,
        private readonly int $maxLeaseSeconds,
    ) {
    }

    public function renew(int $leaseSeconds = 30): bool
    {
        if ($this->released || $leaseSeconds < 1 || $leaseSeconds > $this->maxLeaseSeconds) {
            return false;
        }
        $seconds = $this->clock->now()->getTimestamp();
        if ($seconds > intdiv(PHP_INT_MAX, 1_000) || $seconds < intdiv(PHP_INT_MIN, 1_000)) {
            throw new LockException('Lock clock value is out of range.');
        }
        $now = $seconds * 1_000;
        $duration = $leaseSeconds * 1_000;
        if ($now > PHP_INT_MAX - $duration) {
            throw new LockException('Lock lease expiry is out of range.');
        }
        $nextExpiry = $now + $duration;
        try {
            $renewed = $this->backend->renew($this->name, $this->owner, $now, $nextExpiry);
        } catch (Throwable $exception) {
            throw new LockException('Lock lease renewal failed.', 0, $exception);
        }
        if ($renewed) {
            $this->expiresAtMilliseconds = $nextExpiry;
        }

        return $renewed;
    }

    public function release(): bool
    {
        if ($this->released) {
            return false;
        }
        try {
            $released = $this->backend->release($this->name, $this->owner);
        } catch (Throwable $exception) {
            throw new LockException('Lock release failed.', 0, $exception);
        }
        if ($released) {
            $this->released = true;
        }

        return $released;
    }

    public function isReleased(): bool
    {
        return $this->released;
    }

    public function expiresAtMilliseconds(): int
    {
        return $this->expiresAtMilliseconds;
    }
}
