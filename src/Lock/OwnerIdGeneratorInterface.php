<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Lock;

interface OwnerIdGeneratorInterface
{
    public function generate(): string;
}
