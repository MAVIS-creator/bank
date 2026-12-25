<?php

declare(strict_types=1);

namespace CampusCart\Core;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use Throwable;

final class Database
{
    private static ?PDO $instance = null;

    /**
     * @param array<string, mixed> $dbConfig
     */
    public static function connect(array $dbConfig): PDO
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $dbConfig['host'],
            (int) $dbConfig['port'],
            $dbConfig['name'],
            $dbConfig['charset'] ?? 'utf8mb4'
        );

        $pdo = new PDO($dsn, (string) $dbConfig['user'], (string) $dbConfig['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);

        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $pdo->exec("SET SESSION innodb_lock_wait_timeout = 10");

        self::$instance = $pdo;
        return $pdo;
    }

    /**
     * Runs a database transaction with automatic rollback on error
     * and bounded retry on transient InnoDB deadlocks / lock timeouts.
     *
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public static function transaction(PDO $pdo, callable $callback, int $maxRetries = 3): mixed
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                if (!$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                }
                $result = $callback($pdo);
                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }
                return $result;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($attempt < $maxRetries && self::isDeadlock($e)) {
                    // Bounded jittered backoff (15ms - 60ms) before retry
                    usleep(random_int(15000, 60000));
                    continue;
                }

                throw $e;
            }
        }
    }

    public static function isDeadlock(Throwable $e): bool
    {
        if (!$e instanceof PDOException) {
            return false;
        }
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        return $sqlState === '40001' || $driverCode === 1213 || $driverCode === 1205;
    }

    public static function isDuplicateEntry(Throwable $e): bool
    {
        if (!$e instanceof PDOException) {
            return false;
        }
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        return $sqlState === '23000' && $driverCode === 1062;
    }

    public static function toIsoUtc(?string $mysqlDatetime): ?string
    {
        if ($mysqlDatetime === null || $mysqlDatetime === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($mysqlDatetime, new DateTimeZone('UTC'));
            return $dt->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable) {
            return $mysqlDatetime;
        }
    }
}
