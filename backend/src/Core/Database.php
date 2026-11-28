<?php

declare(strict_types=1);

final class Database
{
    private static ?PDO $pdo = null;

    public static function init(array $config): void
    {
        if (self::$pdo !== null) {
            return;
        }
        foreach (['storage_path', 'upload_dir', 'log_dir'] as $key) {
            $dir = $config[$key];
            if (!is_dir($dir)) {
                mkdir($dir, 0750, true);
            }
        }
        date_default_timezone_set($config['timezone'] ?? 'Asia/Tokyo');

        self::$pdo = new PDO('sqlite:' . $config['db_file'], null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        self::$pdo->exec('PRAGMA journal_mode = WAL');
        self::$pdo->exec('PRAGMA busy_timeout = 5000');
        self::$pdo->exec('PRAGMA foreign_keys = ON');

        self::migrate();
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            throw new RuntimeException('Database is not initialized');
        }
        return self::$pdo;
    }

    private static function migrate(): void
    {
        $dir = SIGMA_ROOT . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'migrations';
        $files = glob($dir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        sort($files);
        if (!$files) {
            throw new RuntimeException('No migration files found in ' . $dir);
        }
        $pdo = self::$pdo;
        foreach ($files as $file) {
            if (!preg_match('/^(\d+)_/', basename($file), $m)) {
                continue;
            }
            $version = (int) $m[1];
            $applied = 0;
            try {
                $applied = (int) $pdo->query('SELECT COALESCE(MAX(version), 0) FROM schema_migrations')->fetchColumn();
            } catch (Throwable $e) {
                // schema_migrations が無い = 初回
            }
            if ($applied >= $version) {
                continue;
            }
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException('Failed to read migration: ' . $file);
            }
            $pdo->beginTransaction();
            try {
                $pdo->exec($sql);
                $pdo->exec("INSERT INTO schema_migrations (version, applied_at) VALUES ($version, datetime('now'))");
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw new RuntimeException('Migration ' . $version . ' failed: ' . $e->getMessage(), 0, $e);
            }
        }
    }

    // ---- クエリヘルパ ----

    public static function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll();
    }

    public static function value(string $sql, array $params = [])
    {
        return self::query($sql, $params)->fetchColumn();
    }
}
