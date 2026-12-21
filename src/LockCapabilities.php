<?php

declare(strict_types=1);

namespace GouveaTech\Cache;

final class LockCapabilities
{
    public function __construct(
        public readonly bool $sharedAcrossProcesses,
        public readonly bool $sharedAcrossHosts,
        public readonly bool $atomicAcquire,
        public readonly bool $atomicRenew,
        public readonly bool $atomicRelease,
    ) {
    }
}
