<?php

namespace App\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

class SqliteWriteTransaction
{
    private const BUSY_TIMEOUT = 250;

    private const MAX_ATTEMPTS = 3;

    /**
     * Run a database-only operation after reserving the SQLite writer on the supplied connection.
     * The callback may be rerun after a confirmed busy failure and successful rollback.
     */
    public function run(Connection $connection, Closure $operation): mixed
    {
        if ($connection->getDriverName() !== 'sqlite') {
            throw new LogicException('SQLite writer reservation requires a SQLite connection.');
        }

        $pdo = $connection->getPdo();
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new LogicException('SQLite writer reservation requires its own transaction.');
        }

        $previousTimeout = $this->busyTimeout($pdo);

        try {
            $this->setBusyTimeout($pdo, self::BUSY_TIMEOUT);

            for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
                $committing = false;
                try {
                    $connection->beginTransaction();
                    $this->assertConnection($connection, $pdo);
                    $connection->affectingStatement('UPDATE users SET id = id WHERE 0');

                    $result = $operation($connection);
                    $this->assertConnection($connection, $pdo);
                    $committing = true;
                    $connection->commit();
                    $this->assertIdle($connection, $pdo);

                    return $result;
                } catch (Throwable $failure) {
                    // SQLite BUSY at commit is retryable only if PDO still owns the uncommitted transaction.
                    $wasOpen = $this->rollback($connection, $pdo);

                    if (($committing && ! $wasOpen) || ! $this->isBusy($failure) || $attempt === self::MAX_ATTEMPTS) {
                        throw $failure;
                    }

                    $this->pauseBeforeRetry();
                }
            }
        } finally {
            if ($connection->getRawPdo() === $pdo) {
                try {
                    $this->setBusyTimeout($pdo, $previousTimeout);
                } catch (Throwable) {
                    // A confirmed commit remains valid, but this connection should not be reused.
                    DB::purge($connection->getName());
                }
            }
        }

        throw new RuntimeException('SQLite writer reservation ended without a result.');
    }

    private function isBusy(Throwable $failure): bool
    {
        return $failure instanceof PDOException
            && ($failure->errorInfo[0] ?? null) === 'HY000'
            && in_array($failure->errorInfo[1] ?? null, [5, 261, 517, 773], true);
    }

    protected function pauseBeforeRetry(): void
    {
        usleep(random_int(5_000, 20_000));
    }

    private function busyTimeout(PDO $pdo): int
    {
        $timeout = $pdo->query('PRAGMA busy_timeout')->fetchColumn();
        if (! is_int($timeout) || $timeout < 0) {
            throw new RuntimeException('Could not verify the SQLite busy timeout.');
        }

        return $timeout;
    }

    private function setBusyTimeout(PDO $pdo, int $timeout): void
    {
        $pdo->exec('PRAGMA busy_timeout = '.$timeout);
        if ($this->busyTimeout($pdo) !== $timeout) {
            throw new RuntimeException('Could not set the SQLite busy timeout.');
        }
    }

    private function assertConnection(Connection $connection, PDO $pdo): void
    {
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 1 || ! $pdo->inTransaction()) {
            throw new RuntimeException('SQLite writer transaction state is inconsistent.');
        }
    }

    private function assertIdle(Connection $connection, PDO $pdo): void
    {
        if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new RuntimeException('SQLite writer transaction could not be closed.');
        }
    }

    private function rollback(Connection $connection, PDO $pdo): bool
    {
        try {
            if ($connection->getRawPdo() !== $pdo || $connection->transactionLevel() > 1) {
                throw new RuntimeException('SQLite writer transaction ownership is uncertain.');
            }

            $wasOpen = $pdo->inTransaction();
            if ($connection->transactionLevel() === 1) {
                $connection->rollBack();
            }
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $this->assertIdle($connection, $pdo);

            return $wasOpen;
        } catch (Throwable) {
            DB::purge($connection->getName());

            throw new RuntimeException('Could not clean up the SQLite writer transaction.');
        }
    }
}
