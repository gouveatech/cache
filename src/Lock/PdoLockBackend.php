<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Lock;

use GouveaTech\Cache\Contract\LockBackendInterface;
use GouveaTech\Cache\Exception\LockException;
use GouveaTech\Cache\LockCapabilities;
use PDO;
use PDOStatement;
use Throwable;

final class PdoLockBackend implements LockBackendInterface
{
    private readonly string $driver;

    private readonly string $table;

    public function __construct(private readonly PDO $pdo, string $tablePrefix = 'gtc_', bool $initializeSchema = true)
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,19}\z/D', $tablePrefix) !== 1) {
            throw new LockException('PDO lock table prefix is invalid.');
        }
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable $exception) {
            throw new LockException('PDO lock driver is unavailable.', 0, $exception);
        }
        if (!in_array($driver, ['sqlite', 'mysql'], true)) {
            throw new LockException('PDO locks support only SQLite and MySQL.');
        }
        $this->driver = $driver;
        $this->table = $tablePrefix . 'cache_locks';
        if ($initializeSchema) {
            try {
                $integerType = $driver === 'mysql' ? 'BIGINT' : 'INTEGER';
                $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table . ' (lock_key VARCHAR(191) NOT NULL PRIMARY KEY, owner VARCHAR(128) NOT NULL, expires_at ' . $integerType . ' NOT NULL)');
            } catch (Throwable $exception) {
                throw new LockException('PDO lock schema could not be initialized.', 0, $exception);
            }
        }
    }

    public function capabilities(): LockCapabilities
    {
        return new LockCapabilities(true, $this->driver === 'mysql', true, true, true);
    }

    public function tryAcquire(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool
    {
        try {
            if ($this->driver === 'sqlite') {
                $sql = 'INSERT INTO ' . $this->table . ' (lock_key, owner, expires_at) VALUES (:key, :owner, :expires) '
                    . 'ON CONFLICT(lock_key) DO UPDATE SET owner = excluded.owner, expires_at = excluded.expires_at '
                    . 'WHERE ' . $this->table . '.expires_at <= :now';
                $this->run($sql, ['key' => $name, 'owner' => $owner, 'expires' => $expiresAtMilliseconds, 'now' => $nowMilliseconds]);
            } else {
                $sql = 'INSERT INTO ' . $this->table . ' (lock_key, owner, expires_at) VALUES (?, ?, ?) '
                    . 'ON DUPLICATE KEY UPDATE owner = IF(expires_at <= ?, VALUES(owner), owner), '
                    . 'expires_at = IF(expires_at <= ?, VALUES(expires_at), expires_at)';
                $this->run($sql, [$name, $owner, $expiresAtMilliseconds, $nowMilliseconds, $nowMilliseconds]);
            }
            $current = $this->current($name);

            return $current !== null && $current['owner'] === $owner && $current['expiresAt'] === $expiresAtMilliseconds;
        } catch (Throwable $exception) {
            throw new LockException('PDO lock acquisition failed.', 0, $exception);
        }
    }

    public function renew(string $name, string $owner, int $nowMilliseconds, int $expiresAtMilliseconds): bool
    {
        try {
            $statement = $this->run(
                'UPDATE ' . $this->table . ' SET expires_at = :expires WHERE lock_key = :key AND ' . $this->ownerEquals() . ' AND expires_at > :now',
                ['expires' => $expiresAtMilliseconds, 'key' => $name, 'owner' => $owner, 'now' => $nowMilliseconds],
            );
            if ($statement->rowCount() > 0) {
                return true;
            }
            // MySQL reports changed rows, not matched rows: renewing to the expiry already stored changes nothing
            // even though the caller still owns the lease. The row is trusted only if owner and expiry both match.
            $current = $this->current($name);

            return $current !== null && $current['owner'] === $owner && $current['expiresAt'] === $expiresAtMilliseconds;
        } catch (Throwable $exception) {
            throw new LockException('PDO lock renewal failed.', 0, $exception);
        }
    }

    public function release(string $name, string $owner): bool
    {
        try {
            $statement = $this->run(
                'DELETE FROM ' . $this->table . ' WHERE lock_key = :key AND ' . $this->ownerEquals(),
                ['key' => $name, 'owner' => $owner],
            );

            return $statement->rowCount() > 0;
        } catch (Throwable $exception) {
            throw new LockException('PDO lock release failed.', 0, $exception);
        }
    }

    /** MySQL compares text with a case-insensitive, padded collation by default; owner identity must be byte-exact. */
    private function ownerEquals(): string
    {
        return $this->driver === 'mysql' ? 'CAST(owner AS BINARY) = CAST(:owner AS BINARY)' : 'owner = :owner';
    }

    /** @param array<int|string, mixed> $parameters */
    private function run(string $sql, array $parameters): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        // A connection configured with PDO::ERRMODE_SILENT reports failure only through return values.
        if (!$statement instanceof PDOStatement || $statement->execute($parameters) === false) {
            throw new LockException('PDO lock statement failed.');
        }

        return $statement;
    }

    /** @return array{owner: string, expiresAt: int}|null */
    private function current(string $name): ?array
    {
        $statement = $this->run('SELECT owner, expires_at FROM ' . $this->table . ' WHERE lock_key = :key', ['key' => $name]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_string($row['owner'] ?? null) || !is_numeric($row['expires_at'] ?? null)) {
            return null;
        }

        return ['owner' => $row['owner'], 'expiresAt' => (int) $row['expires_at']];
    }
}
