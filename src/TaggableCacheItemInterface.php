<?php

declare(strict_types=1);

namespace GouveaTech\Cache;

use Psr\Cache\CacheItemInterface;

interface TaggableCacheItemInterface extends CacheItemInterface
{
    public function tag(string ...$tags): static;
}
