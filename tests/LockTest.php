<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Tests;

use DateTimeImmutable;
use GouveaTech\Cache\Contract\LockBackendInterface;
use GouveaTech\Cache\Lock\ArrayLockBackend;
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Cache\LockCapabilities;
use GouveaTech\Cache\Tests\Support\FrozenClock;
use GouveaTech\Cache\Tests\Support\SequenceOwnerIdGenerator;
use PHPUnit\Framework\TestCase;

final class LockTest extends TestCase
{
    public function testLeaseExpiryAllowsReacquisitionAndOldOwnerCannotReleaseNewLease(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        $backend = new ArrayLockBackend();
        $manager = new LockManager($backend, $clock, new SequenceOwnerIdGenerator());
        $oldLease = $manager->tryAcquire('job:nightly', 1);
        self::assertNotNull($oldLease);
        self::assertNull($manager->tryAcquire('job:nightly', 1));

        $clock->advanceSeconds(1);
        $newLease = $manager->tryAcquire('job:nightly', 5);
        self::assertNotNull($newLease);
        self::assertFalse($oldLease->release());
        self::assertFalse($oldLease->isReleased());
        self::assertFalse($newLease->isReleased());
        self::assertTrue($newLease->release());
        self::assertFalse($newLease->release());
    }

    public function testLeaseRenewalFailsAfterExpiryAndCannotResurrectOldOwner(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        $backend = new ArrayLockBackend();
        $manager = new LockManager($backend, $clock, new SequenceOwnerIdGenerator());
        $lease = $manager->tryAcquire('resource', 1);
        self::assertNotNull($lease);
        $clock->advanceSeconds(1);
        self::assertFalse($lease->renew(10));
        self::assertNotNull($manager->tryAcquire('resource', 5));
    }

    public function testWaitingIsBoundedByConfiguredMaximum(): void
    {
        $manager = new LockManager(new ArrayLockBackend(), maxWaitSeconds: 0.05);
        $lease = $manager->tryAcquire('bounded', 2);
        self::assertNotNull($lease);
        $started = hrtime(true);
        self::assertNull($manager->acquire('bounded', 0.04, 2));
        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        self::assertLessThan(0.5, $elapsed);
    }

    public function testLateBackendAcquisitionIsReleasedAfterWaitDeadline(): void
    {
        $backend = new class implements LockBackendInterface {
            public bool $held = false;

            public function capabilities(): LockCapabilities
            {
                return new LockCapabilities(true, false, true, true, true);
            }

            public function tryAcquire(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool
            {
                usleep(30_000);
                $this->held = true;

                return true;
            }

            public function renew(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool
            {
                return false;
            }

            public function release(string $name, string $owner): bool
            {
                $wasHeld = $this->held;
                $this->held = false;

                return $wasHeld;
            }
        };
        $manager = new LockManager($backend, maxWaitSeconds: 0.1);

        self::assertNull($manager->acquire('slow-backend', 0.01, 2));
        self::assertFalse($backend->held);
    }

    public function testSubSecondClockPositionDoesNotShortenTheLease(): void
    {
        $backend = new ArrayLockBackend();
        $holderClock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:00.900Z'));
        $holder = new LockManager($backend, $holderClock, new SequenceOwnerIdGenerator());
        $lease = $holder->tryAcquire('precise', 1);
        self::assertNotNull($lease);
        self::assertSame(1_893_456_001_900, $lease->expiresAtMilliseconds());

        $contenderClock = new FrozenClock(new DateTimeImmutable('2030-01-01T00:00:01.000Z'));
        $contender = new LockManager($backend, $contenderClock, new SequenceOwnerIdGenerator());
        self::assertNull($contender->tryAcquire('precise', 1), 'The full requested second must be honoured.');

        $contenderClock->advanceSeconds(1);
        self::assertNotNull($contender->tryAcquire('precise', 1));
    }

    public function testLockCapabilitiesDistinguishProcessLocalArrayBackend(): void
    {
        $capabilities = (new ArrayLockBackend())->capabilities();
        self::assertFalse($capabilities->sharedAcrossProcesses);
        self::assertFalse($capabilities->sharedAcrossHosts);
        self::assertTrue($capabilities->atomicAcquire);
    }
}
