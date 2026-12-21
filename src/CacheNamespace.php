<?php

declare(strict_types=1);

namespace GouveaTech\Cache;

use GouveaTech\Cache\Exception\InvalidCacheKeyException;

final class CacheNamespace
{
    private function __construct(public readonly string $value)
    {
    }

    public static function named(string $name): self
    {
        self::assertSegment($name);

        return new self('app/' . self::encode($name));
    }

    public static function tenant(string $tenantId, string $application = 'default'): self
    {
        self::assertSegment($tenantId);
        self::assertSegment($application);

        return new self('tenant/' . self::encode($tenantId) . '/app/' . self::encode($application));
    }

    public function child(string $segment): self
    {
        self::assertSegment($segment);

        return new self($this->value . '/' . self::encode($segment));
    }

    private static function assertSegment(string $value): void
    {
        if ($value === '' || strlen($value) > 256 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidCacheKeyException('Cache namespace segment is invalid.');
        }
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
