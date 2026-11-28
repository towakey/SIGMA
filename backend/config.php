<?php
// SIGMA 環境設定
// 本番環境では SIGMA_STORAGE_PATH 環境変数で公開ディレクトリ外のパスを指定してください。

declare(strict_types=1);

if (!defined('SIGMA_ROOT')) {
    define('SIGMA_ROOT', dirname(__DIR__));
}

$storagePath = getenv('SIGMA_STORAGE_PATH');
if (!$storagePath) {
    $storagePath = SIGMA_ROOT . DIRECTORY_SEPARATOR . 'storage';
}

return [
    'storage_path' => rtrim($storagePath, '/\\'),
    'db_file' => rtrim($storagePath, '/\\') . DIRECTORY_SEPARATOR . 'sigma.sqlite',
    'upload_dir' => rtrim($storagePath, '/\\') . DIRECTORY_SEPARATOR . 'uploads',
    'log_dir' => rtrim($storagePath, '/\\') . DIRECTORY_SEPARATOR . 'logs',
    'timezone' => 'Asia/Tokyo',
    // 1ファイルあたりのアップロード上限（バイト）。さくら側の PHP 設定も確認すること。
    'max_upload_bytes' => 20 * 1024 * 1024,
];
