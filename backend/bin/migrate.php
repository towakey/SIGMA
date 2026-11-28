<?php
/**
 * DBマイグレーション手動実行用CLI
 * 使い方: php backend/bin/migrate.php
 * ※ APIアクセス時にも自動で実行されるため、通常は不要です。
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLIからのみ実行できます\n");
    exit(1);
}

define('SIGMA_ROOT', dirname(__DIR__, 2));

spl_autoload_register(function (string $class): void {
    $file = SIGMA_ROOT . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'src'
        . DIRECTORY_SEPARATOR . 'Core' . DIRECTORY_SEPARATOR . $class . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

$config = require SIGMA_ROOT . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'config.php';
Database::init($config);
echo "マイグレーション完了: " . $config['db_file'] . "\n";
