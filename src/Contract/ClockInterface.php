<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Contract;

use DateTimeImmutable;

interface ClockInterface
{
    public function now(): DateTimeImmutable;
}
