<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Lock;

use GouveaTech\Cache\Exception\LockException;
use Throwable;

final class RandomOwnerIdGenerator implements OwnerIdGeneratorInterface
{
    public function generate(): string
    {
        try {
            return bin2hex(random_bytes(32));
        } catch (Throwable $exception) {
            throw new LockException('A unique lock owner id could not be generated.', 0, $exception);
        }
    }
}
