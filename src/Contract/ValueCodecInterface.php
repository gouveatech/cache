<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Contract;

interface ValueCodecInterface
{
    /** @throws \GouveaTech\Cache\Exception\CodecException */
    public function encode(mixed $value): string;

    /** @throws \GouveaTech\Cache\Exception\CodecException */
    public function decode(string $payload): mixed;
}
