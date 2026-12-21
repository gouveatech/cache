<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Lock;

use GouveaTech\Cache\Contract\LockBackendInterface;
use GouveaTech\Cache\Exception\LockException;
use GouveaTech\Cache\LockCapabilities;
use Throwable;

final class RedisLockBackend implements LockBackendInterface
{
    public function __construct(private readonly object $client, private readonly string $prefix = 'gouveatech:lock:')
    {
        if (preg_match('/\A[A-Za-z0-9:_-]{1,64}\z/D', $prefix) !== 1) {
            throw new LockException('Redis lock prefix is invalid.');
        }
        foreach (['set', 'eval'] as $method) {
            if (!method_exists($client, $method)) {
                throw new LockException('Redis client does not support atomic lock operations.');
            }
        }
    }

    public function capabilities(): LockCapabilities
    {
        return new LockCapabilities(true, true, true, true, true);
    }

    public function tryAcquire(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool
    {
        $ttl = $expiresAtMilliseconds - $nowMilliseconds;
        if ($ttl < 1) {
            throw new LockException('Redis lock lease duration is invalid.');
        }
        try {
            $result = $this->callClient('set', $this->key($name), $owner, ['nx', 'px' => $ttl]);
        } catch (Throwable $exception) {
            throw new LockException('Redis lock acquisition failed.', 0, $exception);
        }

        return $result === true || $result === 'OK';
    }

    public function renew(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool
    {
        $ttl = $expiresAtMilliseconds - $nowMilliseconds;
        if ($ttl < 1) {
            return false;
        }
        $script = "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('PEXPIRE', KEYS[1], ARGV[2]) else return 0 end";
        try {
            $result = $this->callClient('eval', $script, [$this->key($name), $owner, (string) $ttl], 1);
        } catch (Throwable $exception) {
            throw new LockException('Redis lock renewal failed.', 0, $exception);
        }

        return $result === 1 || $result === true;
    }

    public function release(string $name, string $owner): bool
    {
        $script = "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) else return 0 end";
        try {
            $result = $this->callClient('eval', $script, [$this->key($name), $owner], 1);
        } catch (Throwable $exception) {
            throw new LockException('Redis lock release failed.', 0, $exception);
        }

        return $result === 1 || $result === true;
    }

    private function key(string $name): string
    {
        return $this->prefix . hash('sha256', $name);
    }

    private function callClient(string $method, mixed ...$arguments): mixed
    {
        $callable = [$this->client, $method];
        if (!is_callable($callable)) {
            throw new LockException('Redis client no longer supports a required operation.');
        }

        return call_user_func_array($callable, $arguments);
    }
}
