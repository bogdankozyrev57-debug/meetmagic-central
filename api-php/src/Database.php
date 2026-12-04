<?php

declare(strict_types=1);

namespace Sbor;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Подключение к MySQL/MariaDB (XAMPP). Только PDO prepare + execute,
 * реальные подготовленные выражения (EMULATE_PREPARES=false) — защита от SQL-инъекций.
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        $dsn = Env::get('DB_DSN');
        $user = Env::get('DB_USER');
        if ($dsn === null || $user === null) {
            throw new RuntimeException('DB config missing');
        }
        try {
            self::$pdo = new PDO($dsn, $user, (string) Env::get('DB_PASSWORD', ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            $tz = self::$pdo->prepare("SET time_zone = '+00:00'");
            $tz->execute();
        } catch (PDOException $e) {
            throw new RuntimeException('DB connect failed: ' . $e->getMessage(), 0, $e);
        }
        return self::$pdo;
    }

    /** @return array<int, array<string, mixed>> */
    public static function select(string $sql, array $params = []): array
    {
        $stmt = self::connection()->prepare($sql);
        self::bind($stmt, $params);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public static function selectOne(string $sql, array $params = []): ?array
    {
        return self::select($sql, $params)[0] ?? null;
    }

    public static function execute(string $sql, array $params = []): int
    {
        $stmt = self::connection()->prepare($sql);
        self::bind($stmt, $params);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /** Числа (включая LIMIT/OFFSET) не передаются как строки при native prepares. */
    private static function bind(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $key => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue(is_int($key) ? $key + 1 : ':' . $key, $value, $type);
        }
    }

    public static function tx(callable $fn): mixed
    {
        $pdo = self::connection();
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
