<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Lock;

use GouveaTech\Cache\Contract\LockBackendInterface;
use GouveaTech\Cache\Exception\LockException;
use GouveaTech\Cache\LockCapabilities;
use Throwable;

/** Local filesystem lock backend with process-safe flock guards and expiring owner records. */
final class FileLockBackend implements LockBackendInterface
{
    private readonly string $root;

    public function __construct(string $directory)
    {
        if ($directory === '' || is_link($directory)) {
            throw new LockException('File lock root is invalid.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new LockException('File lock root could not be created.');
        }
        $root = realpath($directory);
        if ($root === false || !is_dir($root)) {
            throw new LockException('File lock root is unavailable.');
        }
        $trimmedRoot = rtrim($root, DIRECTORY_SEPARATOR);
        $this->root = $trimmedRoot === ''
            ? DIRECTORY_SEPARATOR
            : (preg_match('/\A[A-Za-z]:\z/D', $trimmedRoot) === 1 ? $trimmedRoot . DIRECTORY_SEPARATOR : $trimmedRoot);
        $this->ensureDirectory($this->root . DIRECTORY_SEPARATOR . 'leases');
        $this->ensureDirectory($this->root . DIRECTORY_SEPARATOR . 'guards');
    }

    public function capabilities(): LockCapabilities
    {
        return new LockCapabilities(true, false, true, true, true);
    }

    public function tryAcquire(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool
    {
        $acquired = $this->guarded($name, function () use ($name, $owner, $nowMilliseconds, $expiresAtMilliseconds): bool {
            $current = $this->read($name);
            if ($current !== null && $current['expiresAt'] > $nowMilliseconds) {
                return false;
            }
            $this->write($name, $owner, $expiresAtMilliseconds);

            return true;
        });
        if (!is_bool($acquired)) {
            throw new LockException('File lock backend returned an invalid acquisition result.');
        }

        return $acquired;
    }

    public function renew(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool
    {
        $renewed = $this->guarded($name, function () use ($name, $owner, $nowMilliseconds, $expiresAtMilliseconds): bool {
            $current = $this->read($name);
            if ($current === null || $current['owner'] !== $owner || $current['expiresAt'] <= $nowMilliseconds) {
                return false;
            }
            $this->write($name, $owner, $expiresAtMilliseconds);

            return true;
        });
        if (!is_bool($renewed)) {
            throw new LockException('File lock backend returned an invalid renewal result.');
        }

        return $renewed;
    }

    public function release(string $name, string $owner): bool
    {
        $released = $this->guarded($name, function () use ($name, $owner): bool {
            $current = $this->read($name);
            if ($current === null || $current['owner'] !== $owner) {
                return false;
            }
            $path = $this->leasePath($name);
            if (is_file($path) && !@unlink($path)) {
                throw new LockException('File lock lease could not be released.');
            }

            return true;
        });
        if (!is_bool($released)) {
            throw new LockException('File lock backend returned an invalid release result.');
        }

        return $released;
    }

    /** @param callable(): mixed $callback */
    private function guarded(string $name, callable $callback): mixed
    {
        $hash = hash('sha256', $name);
        $path = $this->root . DIRECTORY_SEPARATOR . 'guards' . DIRECTORY_SEPARATOR . 'shard-' . substr($hash, 0, 2) . '.lock';
        $this->assertInsideRoot(dirname($path));
        if (is_link($path)) {
            throw new LockException('File lock guard cannot be a symbolic link.');
        }
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new LockException('File lock guard could not be opened.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new LockException('File lock guard could not be acquired.');
            }

            return $callback();
        } catch (Throwable $exception) {
            if ($exception instanceof LockException) {
                throw $exception;
            }
            throw new LockException('File lock operation failed.', 0, $exception);
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array{owner: string, expiresAt: int}|null */
    private function read(string $name): ?array
    {
        $path = $this->leasePath($name);
        if (is_link($path)) {
            throw new LockException('File lock lease cannot be a symbolic link.');
        }
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || strlen($raw) > 512) {
            @unlink($path);

            return null;
        }
        try {
            $record = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            @unlink($path);

            return null;
        }
        if (!is_array($record) || !is_string($record['owner'] ?? null) || !is_int($record['expiresAt'] ?? null)) {
            @unlink($path);

            return null;
        }

        return ['owner' => $record['owner'], 'expiresAt' => $record['expiresAt']];
    }

    private function write(string $name, string $owner, int $expiresAtMilliseconds): void
    {
        $record = json_encode(['owner' => $owner, 'expiresAt' => $expiresAtMilliseconds], JSON_THROW_ON_ERROR);
        $path = $this->leasePath($name);
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(12));
        $handle = @fopen($temporary, 'x+b');
        if ($handle === false) {
            throw new LockException('File lock lease could not be written.');
        }
        try {
            $written = fwrite($handle, $record);
            if ($written !== strlen($record) || !fflush($handle)) {
                throw new LockException('File lock lease could not be flushed.');
            }
            if (function_exists('fsync') && !fsync($handle)) {
                throw new LockException('File lock lease could not be synchronized.');
            }
        } catch (Throwable $exception) {
            fclose($handle);
            @unlink($temporary);
            if ($exception instanceof LockException) {
                throw $exception;
            }
            throw new LockException('File lock lease could not be written.', 0, $exception);
        }
        fclose($handle);
        if (is_link($path)) {
            @unlink($temporary);
            throw new LockException('File lock lease cannot be a symbolic link.');
        }
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new LockException('File lock lease replacement failed.');
        }
    }

    private function leasePath(string $name): string
    {
        $path = $this->root . DIRECTORY_SEPARATOR . 'leases' . DIRECTORY_SEPARATOR . hash('sha256', $name) . '.lease';
        $this->assertInsideRoot(dirname($path));

        return $path;
    }

    private function ensureDirectory(string $path): void
    {
        if (is_link($path)) {
            throw new LockException('File lock directory cannot be a symbolic link.');
        }
        $this->assertInsideRoot(dirname($path));
        if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
            throw new LockException('File lock directory could not be created.');
        }
        $this->assertInsideRoot($path);
    }

    private function assertInsideRoot(string $path): void
    {
        if (is_link($path)) {
            throw new LockException('File lock path cannot be a symbolic link.');
        }
        $resolved = realpath($path);
        if ($resolved === false) {
            throw new LockException('File lock path is unavailable.');
        }
        $prefix = str_ends_with($this->root, DIRECTORY_SEPARATOR) ? $this->root : $this->root . DIRECTORY_SEPARATOR;
        if ($resolved !== $this->root && !str_starts_with($resolved . DIRECTORY_SEPARATOR, $prefix)) {
            throw new LockException('File lock path escapes its configured root.');
        }
    }
}
