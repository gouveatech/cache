<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Store;

use GouveaTech\Cache\Contract\CacheStoreInterface;
use GouveaTech\Cache\DriverCapabilities;
use GouveaTech\Cache\Exception\CacheException;
use Throwable;

/** File-backed store. Files are addressed by hashes and all access is serialized by flock. */
final class FileStore implements CacheStoreInterface
{
    private readonly string $root;

    public function __construct(
        string $directory,
        private readonly int $maxValueBytes = 2_097_152,
    ) {
        if ($directory === '' || $maxValueBytes < 128 || $maxValueBytes > 67_108_864) {
            throw new CacheException('File store configuration is invalid.');
        }
        if (is_link($directory)) {
            throw new CacheException('File store root cannot be a symbolic link.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new CacheException('File store root could not be created.');
        }
        $realRoot = realpath($directory);
        if ($realRoot === false || !is_dir($realRoot)) {
            throw new CacheException('File store root is unavailable.');
        }
        $trimmedRoot = rtrim($realRoot, DIRECTORY_SEPARATOR);
        $this->root = $trimmedRoot === ''
            ? DIRECTORY_SEPARATOR
            : (preg_match('/\A[A-Za-z]:\z/D', $trimmedRoot) === 1 ? $trimmedRoot . DIRECTORY_SEPARATOR : $trimmedRoot);

        foreach (['entries', 'locks', 'versions'] as $subdirectory) {
            $this->ensureDirectory($this->root . DIRECTORY_SEPARATOR . $subdirectory);
        }
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities(true, true, false, true);
    }

    public function fetch(string $key, int $now): ?string
    {
        $value = $this->withKeyLock($key, function () use ($key, $now): ?string {
            $path = $this->entryPath($key);
            $this->assertRegularFilePath($path);
            if (!is_file($path)) {
                return null;
            }
            $raw = @file_get_contents($path);
            if (!is_string($raw) || strlen($raw) > ($this->maxValueBytes * 2) + 256) {
                @unlink($path);

                return null;
            }
            try {
                $record = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                @unlink($path);

                return null;
            }
            if (!is_array($record) || (!is_int($record['expiresAt'] ?? null) && ($record['expiresAt'] ?? null) !== null)
                || !is_string($record['value'] ?? null)) {
                @unlink($path);

                return null;
            }
            if ($record['expiresAt'] !== null && $record['expiresAt'] <= $now) {
                @unlink($path);

                return null;
            }
            $value = base64_decode($record['value'], true);
            if ($value === false || strlen($value) > $this->maxValueBytes) {
                @unlink($path);

                return null;
            }

            return $value;
        });
        if ($value !== null && !is_string($value)) {
            throw new CacheException('File store returned an invalid cache value.');
        }

        return $value;
    }

    public function put(string $key, string $value, ?int $expiresAt, int $now): void
    {
        if (strlen($value) > $this->maxValueBytes) {
            throw new CacheException('Cache value exceeds the configured size limit.');
        }
        $record = json_encode([
            'expiresAt' => $expiresAt,
            'value' => base64_encode($value),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->withKeyLock($key, function () use ($key, $record): void {
            $this->atomicWrite($this->entryPath($key), $record);
        });
    }

    public function delete(string $key): void
    {
        $this->withKeyLock($key, function () use ($key): void {
            $path = $this->entryPath($key);
            if (is_file($path) && !@unlink($path)) {
                throw new CacheException('Cache entry could not be deleted.');
            }
        });
    }

    public function deleteIfValue(string $key, string $expected): bool
    {
        $deleted = $this->withKeyLock($key, function () use ($key, $expected): bool {
            $path = $this->entryPath($key);
            $this->assertRegularFilePath($path);
            if (!is_file($path)) {
                return false;
            }
            $raw = @file_get_contents($path);
            if (!is_string($raw)) {
                return false;
            }
            try {
                $record = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return false;
            }
            $current = is_array($record) && is_string($record['value'] ?? null)
                ? base64_decode($record['value'], true)
                : false;
            if ($current !== $expected) {
                return false;
            }
            if (!@unlink($path)) {
                throw new CacheException('Cache entry could not be deleted.');
            }

            return true;
        });
        if (!is_bool($deleted)) {
            throw new CacheException('File store returned an invalid delete result.');
        }

        return $deleted;
    }

    public function version(string $key): int
    {
        $version = $this->withVersionLock($key, function () use ($key): int {
            $path = $this->versionPath($key);
            $this->assertRegularFilePath($path);
            if (!is_file($path)) {
                return 0;
            }
            $raw = @file_get_contents($path);
            if (!is_string($raw) || preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $raw) !== 1) {
                throw new CacheException('Cache version metadata is corrupted.');
            }
            $value = filter_var($raw, FILTER_VALIDATE_INT);
            if (!is_int($value) || $value < 0) {
                throw new CacheException('Cache version metadata is out of range.');
            }

            return $value;
        });
        if (!is_int($version) || $version < 0) {
            throw new CacheException('File store returned invalid version metadata.');
        }

        return $version;
    }

    public function incrementVersion(string $key): int
    {
        $version = $this->withVersionLock($key, function () use ($key): int {
            $path = $this->versionPath($key);
            $this->assertRegularFilePath($path);
            $current = 0;
            if (is_file($path)) {
                $raw = @file_get_contents($path);
                $parsed = is_string($raw) ? filter_var($raw, FILTER_VALIDATE_INT) : false;
                if (!is_int($parsed) || $parsed < 0) {
                    throw new CacheException('Cache version metadata is corrupted.');
                }
                $current = $parsed;
            }
            if ($current === PHP_INT_MAX) {
                throw new CacheException('Cache version counter is exhausted.');
            }
            $next = $current + 1;
            $this->atomicWrite($path, (string) $next);

            return $next;
        });
        if (!is_int($version) || $version < 1) {
            throw new CacheException('File store returned invalid version metadata.');
        }

        return $version;
    }

    private function entryPath(string $key): string
    {
        $hash = hash('sha256', $key);
        $directory = $this->root . DIRECTORY_SEPARATOR . 'entries' . DIRECTORY_SEPARATOR . substr($hash, 0, 2);
        $this->ensureDirectory($directory);

        return $directory . DIRECTORY_SEPARATOR . $hash . '.entry';
    }

    private function versionPath(string $key): string
    {
        $hash = hash('sha256', $key);
        $directory = $this->root . DIRECTORY_SEPARATOR . 'versions' . DIRECTORY_SEPARATOR . substr($hash, 0, 2);
        $this->ensureDirectory($directory);

        return $directory . DIRECTORY_SEPARATOR . $hash . '.version';
    }

    /** @param callable(): mixed $callback */
    private function withKeyLock(string $key, callable $callback): mixed
    {
        $shard = substr(hash('sha256', $key), 0, 2);

        return $this->withLockPath($this->root . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . 'entry-' . $shard . '.lock', $callback);
    }

    /** @param callable(): mixed $callback */
    private function withVersionLock(string $key, callable $callback): mixed
    {
        $shard = substr(hash('sha256', $key), 0, 2);

        return $this->withLockPath($this->root . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . 'version-' . $shard . '.lock', $callback);
    }

    /** @param callable(): mixed $callback */
    private function withLockPath(string $path, callable $callback): mixed
    {
        $this->assertInsideRoot(dirname($path));
        if (is_link($path)) {
            throw new CacheException('File store lock cannot be a symbolic link.');
        }
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new CacheException('File store lock could not be opened.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new CacheException('File store lock could not be acquired.');
            }

            return $callback();
        } catch (Throwable $exception) {
            if ($exception instanceof CacheException) {
                throw $exception;
            }

            throw new CacheException('File store operation failed.', 0, $exception);
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function atomicWrite(string $path, string $contents): void
    {
        $this->assertInsideRoot(dirname($path));
        $this->assertRegularFilePath($path);
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(12));
        $handle = @fopen($temporary, 'x+b');
        if ($handle === false) {
            throw new CacheException('Temporary cache file could not be created.');
        }
        try {
            $offset = 0;
            $length = strlen($contents);
            while ($offset < $length) {
                $written = fwrite($handle, substr($contents, $offset));
                if (!is_int($written) || $written < 1) {
                    throw new CacheException('Temporary cache file could not be written.');
                }
                $offset += $written;
            }
            if (!fflush($handle)) {
                throw new CacheException('Temporary cache file could not be flushed.');
            }
            if (function_exists('fsync') && !fsync($handle)) {
                throw new CacheException('Temporary cache file could not be synchronized.');
            }
        } catch (Throwable $exception) {
            fclose($handle);
            @unlink($temporary);
            if ($exception instanceof CacheException) {
                throw $exception;
            }
            throw new CacheException('Temporary cache file could not be written.', 0, $exception);
        }
        fclose($handle);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new CacheException('Atomic cache file replacement failed.');
        }
    }

    private function ensureDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new CacheException('File store directory cannot be a symbolic link.');
        }
        $this->assertInsideRoot(dirname($directory));
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new CacheException('File store directory could not be created.');
        }
        $this->assertInsideRoot($directory);
    }

    private function assertRegularFilePath(string $path): void
    {
        if (is_link($path)) {
            throw new CacheException('File store entry cannot be a symbolic link.');
        }
    }

    private function assertInsideRoot(string $path): void
    {
        if (is_link($path)) {
            throw new CacheException('File store path cannot be a symbolic link.');
        }
        $resolved = realpath($path);
        if ($resolved === false) {
            throw new CacheException('File store path is unavailable.');
        }
        $rootPrefix = str_ends_with($this->root, DIRECTORY_SEPARATOR) ? $this->root : $this->root . DIRECTORY_SEPARATOR;
        if ($resolved !== $this->root && !str_starts_with($resolved . DIRECTORY_SEPARATOR, $rootPrefix)) {
            throw new CacheException('File store path escapes its configured root.');
        }
    }
}
