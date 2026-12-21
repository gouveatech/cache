<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Store;

use GouveaTech\Cache\Contract\CacheStoreInterface;
use GouveaTech\Cache\DriverCapabilities;
use GouveaTech\Cache\Exception\CacheException;
use Throwable;

/** PhpRedis adapter. The extension and client are optional and supplied by the application. */
final class RedisStore implements CacheStoreInterface
{
    /** Redis rejects an expiry that overflows its millisecond clock, so "practically forever" is capped at 100 years. */
    private const MAX_TTL_SECONDS = 3_153_600_000;

    public function __construct(
        private readonly object $client,
        private readonly string $prefix = 'gouveatech:cache:',
        private readonly int $maxValueBytes = 2_097_152,
    ) {
        if (preg_match('/\A[A-Za-z0-9:_-]{1,64}\z/D', $prefix) !== 1 || $maxValueBytes < 128 || $maxValueBytes > 67_108_864) {
            throw new CacheException('Redis store configuration is invalid.');
        }
        foreach (['get', 'set', 'del', 'incr', 'eval'] as $method) {
            if (!method_exists($client, $method)) {
                throw new CacheException('Redis client does not support the required atomic operations.');
            }
        }
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities(true, true, true, true);
    }

    public function fetch(string $key, int $now): ?string
    {
        try {
            $value = $this->callClient('get', $this->entryKey($key));
        } catch (Throwable $exception) {
            throw new CacheException('Redis cache read failed.', 0, $exception);
        }
        if ($value === false || $value === null) {
            return null;
        }
        if (!is_string($value) || strlen($value) > $this->maxValueBytes) {
            // An entry this store could not have written is a miss, as in the other drivers; the next put replaces it.
            return null;
        }

        return $value;
    }

    public function put(string $key, string $value, ?int $expiresAt, int $now): void
    {
        if (strlen($value) > $this->maxValueBytes) {
            throw new CacheException('Cache value exceeds the configured size limit.');
        }
        try {
            if ($expiresAt !== null) {
                $ttl = $expiresAt - $now;
                if ($ttl <= 0) {
                    $this->callClient('del', $this->entryKey($key));

                    return;
                }
                $result = $this->callClient('set', $this->entryKey($key), $value, ['ex' => min($ttl, self::MAX_TTL_SECONDS)]);
            } else {
                $result = $this->callClient('set', $this->entryKey($key), $value);
            }
        } catch (Throwable $exception) {
            throw new CacheException('Redis cache write failed.', 0, $exception);
        }
        if ($result !== true && $result !== 'OK') {
            throw new CacheException('Redis cache write was not acknowledged.');
        }
    }

    public function delete(string $key): void
    {
        try {
            $this->callClient('del', $this->entryKey($key));
        } catch (Throwable $exception) {
            throw new CacheException('Redis cache delete failed.', 0, $exception);
        }
    }

    public function deleteIfValue(string $key, string $expected): bool
    {
        $script = "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) else return 0 end";
        try {
            $result = $this->callClient('eval', $script, [$this->entryKey($key), $expected], 1);
        } catch (Throwable $exception) {
            throw new CacheException('Redis conditional delete failed.', 0, $exception);
        }

        return $result === 1 || $result === true;
    }

    public function version(string $key): int
    {
        try {
            $value = $this->callClient('get', $this->versionKey($key));
        } catch (Throwable $exception) {
            throw new CacheException('Redis cache version read failed.', 0, $exception);
        }
        if ($value === false || $value === null) {
            return 0;
        }
        if ((!is_string($value) && !is_int($value)) || preg_match('/\A(?:0|[1-9][0-9]*)\z/D', (string) $value) !== 1) {
            throw new CacheException('Redis cache version metadata is corrupted.');
        }
        $parsed = filter_var((string) $value, FILTER_VALIDATE_INT);
        if (!is_int($parsed) || $parsed < 0) {
            throw new CacheException('Redis cache version metadata is out of range.');
        }

        return $parsed;
    }

    public function incrementVersion(string $key): int
    {
        try {
            $value = $this->callClient('incr', $this->versionKey($key));
        } catch (Throwable $exception) {
            throw new CacheException('Redis cache version update failed.', 0, $exception);
        }
        if (!is_int($value) || $value < 1) {
            throw new CacheException('Redis cache version update was not acknowledged.');
        }

        return $value;
    }

    private function entryKey(string $key): string
    {
        return $this->prefix . 'entry:' . hash('sha256', $key);
    }

    private function versionKey(string $key): string
    {
        return $this->prefix . 'version:' . hash('sha256', $key);
    }

    private function callClient(string $method, mixed ...$arguments): mixed
    {
        $callable = [$this->client, $method];
        if (!is_callable($callable)) {
            throw new CacheException('Redis client no longer supports a required operation.');
        }

        return call_user_func_array($callable, $arguments);
    }
}
