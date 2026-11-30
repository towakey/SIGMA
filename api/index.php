<?php
/**
 * SIGMA REST API エントリポイント
 * ルーティング: .htaccess 経由で /api/v1/* が path パラメータ付きでここに来る想定。
 * ビルトインサーバー利用時はルートの index.php から include される。
 */

declare(strict_types=1);

define('SIGMA_ROOT', dirname(__DIR__));

// ---- オートロード ----
spl_autoload_register(function (string $class): void {
    foreach (['Core', 'Controllers'] as $dir) {
        $file = SIGMA_ROOT . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'src'
            . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR . $class . '.php';
        if (is_file($file)) {
            require_once $file;
            return;
        }
    }
});

// ---- エラーハンドリング ----
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

set_exception_handler(function (Throwable $e): void {
    if (!headers_sent()) {
        if ($e instanceof ApiError) {
            $err = ['code' => $e->errorCode(), 'message' => $e->getMessage()];
            if ($e->fields() !== null) {
                $err['fields'] = $e->fields();
            }
            http_response_code($e->status());
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $err], JSON_UNESCAPED_UNICODE);
            exit;
        }
        error_log('[SIGMA] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'サーバー内部でエラーが発生しました']], JSON_UNESCAPED_UNICODE);
    } else {
        error_log('[SIGMA] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    }
    exit;
});

register_shutdown_function(function (): void {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR], true)) {
        error_log('[SIGMA] fatal: ' . $error['message'] . ' @ ' . $error['file'] . ':' . $error['line']);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'サーバー内部でエラーが発生しました']], JSON_UNESCAPED_UNICODE);
        }
    }
});

// ---- 初期化 ----
$config = require SIGMA_ROOT . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'config.php';
Database::init($config);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

// ---- パス解決 ----
$resolvePath = function (): string {
    if (isset($_GET['path'])) {
        $path = '/' . ltrim((string) $_GET['path'], '/');
    } else {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $pos = strpos($uri, '/api');
        if ($pos !== false) {
            $uri = substr($uri, $pos + 4);
            if (str_starts_with($uri, '/v1')) {
                $uri = substr($uri, 3);
            }
        }
        $path = '/' . trim($uri, '/');
    }
    return $path === '/' ? '/' : rtrim($path, '/');
};
$requestPath = $resolvePath();

// ---- MCP (Streamable HTTP) は専用認証: Bearer APIキー必須・スコープはツールごとに判定 ----
if ($requestPath === '/mcp') {
    $mcpKey = Auth::checkApiKey();
    if ($mcpKey === null) {
        // RFC9728: MCP クライアントがここから OAuth を発見する
        header('WWW-Authenticate: Bearer resource_metadata="' . OAuthController::resourceMetadataUrl() . '"');
        Response::error('unauthorized', 'MCP には Bearer APIキーまたはOAuthトークンが必要です', 401);
    }
    McpServer::handle($mcpKey);
}

// ---- OAuth/メタデータは独自認証または公開のため汎用パイプラインから除外 ----
$sigmaPublic = str_starts_with($requestPath, '/oauth/') || str_starts_with($requestPath, '/well-known/');

// ---- 認証解決（/auth/login 以外で必須） ----
if ($requestPath !== '/auth/login' && !$sigmaPublic) {
    $apiKey = Auth::checkApiKey();
    $sessionUser = Auth::user();

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $isStateChanging = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);

    if ($apiKey !== null) {
        $requiredScope = $isStateChanging ? 'write' : 'read';
        if (!Auth::apiKeyHasScope($apiKey, $requiredScope)) {
            Response::error('forbidden', 'このAPIキーには ' . $requiredScope . ' スコープがありません', 403);
        }
    } elseif ($sessionUser !== null) {
        if ($isStateChanging) {
            Auth::requireCsrf();
        }
    } else {
        Response::error('unauthorized', 'ログインが必要です', 401);
    }
}

// ---- 認証系 ----
$router = new Router();
$router->add('POST', '/auth/login', [AuthController::class, 'login']);
$router->add('POST', '/auth/logout', [AuthController::class, 'logout']);
$router->add('GET', '/auth/me', [AuthController::class, 'me']);
$router->add('PUT', '/auth/password', [AuthController::class, 'changePassword']);
$router->add('GET', '/api-keys', [AuthController::class, 'listApiKeys']);
$router->add('POST', '/api-keys', [AuthController::class, 'createApiKey']);
$router->add('DELETE', '/api-keys/{id}', [AuthController::class, 'revokeApiKey']);

// ---- アイテム ----
$router->add('GET', '/items', [ItemController::class, 'list']);
$router->add('POST', '/items', [ItemController::class, 'create']);
$router->add('GET', '/items/{id}', [ItemController::class, 'show']);
$router->add('PATCH', '/items/{id}', [ItemController::class, 'update']);
$router->add('DELETE', '/items/{id}', [ItemController::class, 'delete']);
$router->add('POST', '/items/{id}/restore', [ItemController::class, 'restore']);
$router->add('GET', '/items/{id}/revisions', [ItemController::class, 'revisions']);
$router->add('POST', '/items/{id}/revisions/{revId}/restore', [ItemController::class, 'restoreRevision']);
$router->add('POST', '/items/{id}/links', [ItemController::class, 'addLink']);
$router->add('DELETE', '/items/{id}/links/{targetId}', [ItemController::class, 'removeLink']);

// ---- 日記 ----
$router->add('GET', '/journals/{date}', [ItemController::class, 'journalGet']);
$router->add('PUT', '/journals/{date}', [ItemController::class, 'journalPut']);

// ---- 習慣 ----
$router->add('POST', '/habits/{id}/logs', [ItemController::class, 'habitLog']);
$router->add('DELETE', '/habits/{id}/logs/{date}', [ItemController::class, 'habitLogDelete']);
$router->add('GET', '/habits/{id}/stats', [ItemController::class, 'habitStats']);

// ---- タグ ----
$router->add('GET', '/tags', [TagController::class, 'list']);
$router->add('POST', '/tags', [TagController::class, 'create']);
$router->add('PATCH', '/tags/{id}', [TagController::class, 'update']);
$router->add('DELETE', '/tags/{id}', [TagController::class, 'delete']);

// ---- 検索・ブックマーク ----
$router->add('GET', '/search', [SearchController::class, 'search']);
$router->add('POST', '/bookmarks/fetch-meta', [BookmarkController::class, 'fetchMeta']);

// ---- 添付ファイル ----
$router->add('GET', '/attachments', [AttachmentController::class, 'list']);
$router->add('POST', '/attachments', [AttachmentController::class, 'upload']);
$router->add('GET', '/attachments/{id}/file', [AttachmentController::class, 'file']);
$router->add('DELETE', '/attachments/{id}', [AttachmentController::class, 'delete']);
$router->add('DELETE', '/attachments/{id}/items/{itemId}', [AttachmentController::class, 'unlink']);

// ---- ダッシュボード・AI連携・エクスポート ----
$router->add('GET', '/dashboard', [MiscController::class, 'dashboard']);
$router->add('GET', '/ai/context', [MiscController::class, 'aiContext']);
$router->add('GET', '/sync/changes', [MiscController::class, 'syncChanges']);
$router->add('POST', '/sync/import', [MiscController::class, 'syncImport']);
$router->add('GET', '/export/json', [MiscController::class, 'exportJson']);

// ---- OAuth 2.0 (MCP クライアント向け) ----
$router->add('GET', '/oauth/authorize', [OAuthController::class, 'authorize']);
$router->add('POST', '/oauth/authorize', [OAuthController::class, 'authorize']);
$router->add('POST', '/oauth/token', [OAuthController::class, 'token']);
$router->add('POST', '/oauth/register', [OAuthController::class, 'register']);
$router->add('GET', '/well-known/{which}', [OAuthController::class, 'metadata']);

$router->run($requestPath);
