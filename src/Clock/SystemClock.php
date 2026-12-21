<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Clock;

use DateTimeImmutable;
use GouveaTech\Cache\Contract\ClockInterface;

final class SystemClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now');
    }
}
