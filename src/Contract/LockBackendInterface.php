<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Contract;

use GouveaTech\Cache\LockCapabilities;

interface LockBackendInterface
{
    public function capabilities(): LockCapabilities;

    public function tryAcquire(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool;

    public function renew(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool;

    public function release(string $name, string $owner): bool;
}
