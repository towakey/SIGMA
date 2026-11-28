<?php
/**
 * オーナーアカウントの作成・パスワード再設定用CLI
 * 使い方:
 *   php backend/bin/create-user.php <username> <password>
 *   既存ユーザー名の場合はパスワードを再設定します。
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

$username = $argv[1] ?? null;
$password = $argv[2] ?? null;

if (!$username || !$password) {
    fwrite(STDERR, "使い方: php backend/bin/create-user.php <username> <password>\n");
    exit(1);
}
if (strlen($password) < 8) {
    fwrite(STDERR, "パスワードは8文字以上にしてください\n");
    exit(1);
}

$config = require SIGMA_ROOT . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'config.php';
Database::init($config);

$now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
$hash = password_hash($password, PASSWORD_DEFAULT);

$existing = Database::one('SELECT id FROM users WHERE username = ?', [$username]);
if ($existing) {
    Database::query('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?', [$hash, $now, $existing['id']]);
    echo "ユーザー '{$username}' のパスワードを再設定しました\n";
} else {
    Database::query(
        'INSERT INTO users (username, password_hash, display_name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
        [$username, $hash, $username, $now, $now]
    );
    echo "ユーザー '{$username}' を作成しました\n";
}
