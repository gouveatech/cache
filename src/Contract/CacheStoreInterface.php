<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Contract;

use GouveaTech\Cache\DriverCapabilities;

/** Byte-oriented storage contract used by the PSR adapters. */
interface CacheStoreInterface
{
    public function capabilities(): DriverCapabilities;

    public function fetch(string $key, int $now): ?string;

    public function put(string $key, string $value, ?int $expiresAt, int $now): void;

    public function delete(string $key): void;

    /** Delete only if the currently stored value still equals $expected. */
    public function deleteIfValue(string $key, string $expected): bool;

    public function version(string $key): int;

    /** Atomically increment and return a version value. */
    public function incrementVersion(string $key): int;
}
