<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Store;

use GouveaTech\Cache\Contract\CacheStoreInterface;
use GouveaTech\Cache\DriverCapabilities;
use GouveaTech\Cache\Exception\CacheException;
use PDO;
use PDOStatement;
use Throwable;

final class PdoStore implements CacheStoreInterface
{
    private readonly string $driver;

    private readonly string $entriesTable;

    private readonly string $versionsTable;

    public function __construct(
        private readonly PDO $pdo,
        string $tablePrefix = 'gtc_',
        private readonly int $maxValueBytes = 2_097_152,
        bool $initializeSchema = true,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,19}\z/D', $tablePrefix) !== 1 || $maxValueBytes < 128 || $maxValueBytes > 67_108_864) {
            throw new CacheException('PDO store configuration is invalid.');
        }
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable $exception) {
            throw new CacheException('PDO store driver is unavailable.', 0, $exception);
        }
        if (!in_array($driver, ['sqlite', 'mysql'], true)) {
            throw new CacheException('PDO store supports only SQLite and MySQL.');
        }
        $this->driver = $driver;
        $this->entriesTable = $tablePrefix . 'cache_entries';
        $this->versionsTable = $tablePrefix . 'cache_versions';
        if ($initializeSchema) {
            $this->createSchema();
        }
    }

    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities(true, true, $this->driver === 'mysql', true);
    }

    public function fetch(string $key, int $now): ?string
    {
        try {
            $statement = $this->prepare('SELECT payload, expires_at FROM ' . $this->entriesTable . ' WHERE cache_key = :key');
            $this->run($statement, ['key' => $key]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            $expiryValue = $row['expires_at'] ?? null;
            if ($expiryValue !== null) {
                if (!is_int($expiryValue) && !is_string($expiryValue)) {
                    return null;
                }
                $expiresAt = filter_var($expiryValue, FILTER_VALIDATE_INT);
                if (!is_int($expiresAt)) {
                    return null;
                }
                if ($expiresAt <= $now) {
                    $delete = $this->prepare('DELETE FROM ' . $this->entriesTable . ' WHERE cache_key = :key AND expires_at <= :now');
                    $this->run($delete, ['key' => $key, 'now' => $now]);

                    return null;
                }
            }
            $payload = $row['payload'] ?? null;
            if (!is_string($payload) || strlen($payload) > $this->maxValueBytes) {
                $this->deleteIfStoredPayload($key, is_string($payload) ? $payload : '');

                return null;
            }

            return $payload;
        } catch (Throwable $exception) {
            throw new CacheException('PDO cache read failed.', 0, $exception);
        }
    }

    public function put(string $key, string $value, ?int $expiresAt, int $now): void
    {
        if (strlen($value) > $this->maxValueBytes) {
            throw new CacheException('Cache value exceeds the configured size limit.');
        }
        if ($this->driver === 'sqlite') {
            $sql = 'INSERT INTO ' . $this->entriesTable . ' (cache_key, payload, expires_at) VALUES (:key, :payload, :expires) '
                . 'ON CONFLICT(cache_key) DO UPDATE SET payload = excluded.payload, expires_at = excluded.expires_at';
        } else {
            $sql = 'INSERT INTO ' . $this->entriesTable . ' (cache_key, payload, expires_at) VALUES (:key, :payload, :expires) '
                . 'ON DUPLICATE KEY UPDATE payload = VALUES(payload), expires_at = VALUES(expires_at)';
        }
        try {
            $this->run($this->prepare($sql), ['key' => $key, 'payload' => $value, 'expires' => $expiresAt]);
        } catch (Throwable $exception) {
            throw new CacheException('PDO cache write failed.', 0, $exception);
        }
    }

    public function delete(string $key): void
    {
        try {
            $this->run($this->prepare('DELETE FROM ' . $this->entriesTable . ' WHERE cache_key = :key'), ['key' => $key]);
        } catch (Throwable $exception) {
            throw new CacheException('PDO cache delete failed.', 0, $exception);
        }
    }

    public function deleteIfValue(string $key, string $expected): bool
    {
        try {
            $statement = $this->prepare('DELETE FROM ' . $this->entriesTable . ' WHERE cache_key = :key AND ' . $this->payloadEquals());
            $this->run($statement, ['key' => $key, 'payload' => $expected]);

            return $statement->rowCount() > 0;
        } catch (Throwable $exception) {
            throw new CacheException('PDO cache delete failed.', 0, $exception);
        }
    }

    public function version(string $key): int
    {
        try {
            $statement = $this->prepare('SELECT version FROM ' . $this->versionsTable . ' WHERE version_key = :key');
            $this->run($statement, ['key' => $key]);
            $value = $statement->fetchColumn();
            if ($value === false) {
                return 0;
            }
            $parsed = filter_var((string) $value, FILTER_VALIDATE_INT);
            if (!is_int($parsed) || $parsed < 0) {
                throw new CacheException('PDO cache version metadata is corrupted.');
            }

            return $parsed;
        } catch (Throwable $exception) {
            if ($exception instanceof CacheException) {
                throw $exception;
            }
            throw new CacheException('PDO cache version read failed.', 0, $exception);
        }
    }

    public function incrementVersion(string $key): int
    {
        if ($this->driver === 'sqlite') {
            $sql = 'INSERT INTO ' . $this->versionsTable . ' (version_key, version) VALUES (:key, 1) '
                . 'ON CONFLICT(version_key) DO UPDATE SET version = version + 1';
        } else {
            $sql = 'INSERT INTO ' . $this->versionsTable . ' (version_key, version) VALUES (:key, 1) '
                . 'ON DUPLICATE KEY UPDATE version = version + 1';
        }
        try {
            $this->run($this->prepare($sql), ['key' => $key]);

            return $this->version($key);
        } catch (Throwable $exception) {
            if ($exception instanceof CacheException) {
                throw $exception;
            }
            throw new CacheException('PDO cache version update failed.', 0, $exception);
        }
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function tablePrefix(): string
    {
        return substr($this->entriesTable, 0, -strlen('cache_entries'));
    }

    public function driverName(): string
    {
        return $this->driver;
    }

    public function createSchema(): void
    {
        $payloadType = $this->driver === 'mysql' ? 'LONGTEXT' : 'TEXT';
        $integerType = $this->driver === 'mysql' ? 'BIGINT' : 'INTEGER';
        $statements = [
            'CREATE TABLE IF NOT EXISTS ' . $this->entriesTable . ' (cache_key VARCHAR(191) NOT NULL PRIMARY KEY, payload ' . $payloadType . ' NOT NULL, expires_at ' . $integerType . ' NULL)',
            'CREATE TABLE IF NOT EXISTS ' . $this->versionsTable . ' (version_key VARCHAR(191) NOT NULL PRIMARY KEY, version ' . $integerType . ' NOT NULL)',
        ];
        try {
            foreach ($statements as $sql) {
                $this->pdo->exec($sql);
            }
        } catch (Throwable $exception) {
            throw new CacheException('PDO cache schema could not be initialized.', 0, $exception);
        }
    }

    private function deleteIfStoredPayload(string $key, string $payload): void
    {
        try {
            $this->run(
                $this->prepare('DELETE FROM ' . $this->entriesTable . ' WHERE cache_key = :key AND ' . $this->payloadEquals()),
                ['key' => $key, 'payload' => $payload],
            );
        } catch (Throwable) {
            // A malformed entry is treated as a miss even if cleanup is unavailable.
        }
    }

    /** MySQL compares text with a case-insensitive, padded collation by default; payload identity must be byte-exact. */
    private function payloadEquals(): string
    {
        return $this->driver === 'mysql' ? 'CAST(payload AS BINARY) = CAST(:payload AS BINARY)' : 'payload = :payload';
    }

    /** @param array<string, mixed> $parameters */
    private function run(PDOStatement $statement, array $parameters): void
    {
        // A connection configured with PDO::ERRMODE_SILENT reports failure only through the return value.
        if ($statement->execute($parameters) === false) {
            throw new CacheException('PDO cache statement failed.');
        }
    }

    private function prepare(string $sql): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if (!$statement instanceof PDOStatement) {
            throw new CacheException('PDO could not prepare a cache statement.');
        }

        return $statement;
    }
}
