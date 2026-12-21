<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Support;

use GouveaTech\Cache\Contract\ClockInterface;
use GouveaTech\Cache\Exception\LockException;

/** @internal Millisecond reading of an injected clock, so a lease lasts as long as the caller asked. */
final class ClockMilliseconds
{
    public static function now(ClockInterface $clock): int
    {
        $moment = $clock->now();
        $seconds = $moment->getTimestamp();
        if ($seconds > intdiv(PHP_INT_MAX, 1_000) - 1 || $seconds < intdiv(PHP_INT_MIN, 1_000) + 1) {
            throw new LockException('Lock clock value is out of range.');
        }

        return ($seconds * 1_000) + (int) $moment->format('v');
    }
}
