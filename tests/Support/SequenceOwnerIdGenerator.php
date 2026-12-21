<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Tests\Support;

use GouveaTech\Cache\Lock\OwnerIdGeneratorInterface;

final class SequenceOwnerIdGenerator implements OwnerIdGeneratorInterface
{
    private int $next = 0;

    public function generate(): string
    {
        return 'owner-' . ++$this->next;
    }
}
