<?php
/**
 * 開発用: PHPビルトインサーバーのルーター
 * 使い方: php -S localhost:8811 dev-server.php
 * （.htaccess が効かないため、ここで同じルーティングをエミュレートする）
 */
declare(strict_types=1);

$uri = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

// API
if (preg_match('#^/api/v1(/|$)#', $uri)) {
    require __DIR__ . '/api/index.php';
    return true;
}

// 機密ディレクトリ保護
if (preg_match('#^/(storage|backend|docs)(/|$)#', $uri)) {
    http_response_code(403);
    echo 'Forbidden';
    return true;
}

// 既存ファイルはビルトインサーバーに任せる（.php は実行される）
$path = __DIR__ . $uri;
if ($uri !== '/' && is_file($path)) {
    return false;
}

// SPA シェル（SCRIPT_NAME を実運用に合わせて偽装）
$_SERVER['SCRIPT_NAME'] = '/index.php';
require __DIR__ . '/index.php';
return true;
