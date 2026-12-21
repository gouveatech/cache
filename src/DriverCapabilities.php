<?php

declare(strict_types=1);

namespace GouveaTech\Cache;

final class DriverCapabilities
{
    public function __construct(
        public readonly bool $persistent,
        public readonly bool $sharedAcrossProcesses,
        public readonly bool $sharedAcrossHosts,
        public readonly bool $atomicVersioning,
    ) {
    }
}
