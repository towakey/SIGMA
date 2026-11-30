<?php

declare(strict_types=1);

final class Auth
{
    private const SESSION_NAME = 'SIGMASESSID';
    private const LOCKOUT_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES = 10;

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name(self::SESSION_NAME);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function login(string $username, string $password): array
    {
        self::startSession();
        $ip = Util::clientIp();
        $since = gmdate('Y-m-d H:i:s', time() - self::LOCKOUT_MINUTES * 60);
        $fails = (int) Database::value(
            'SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND succeeded = 0 AND attempted_at > ?',
            [$ip, $since]
        );
        if ($fails >= self::LOCKOUT_ATTEMPTS) {
            Response::error('locked', 'ログイン失敗が多いため一時的にロックされています。しばらく待ってから再試行してください。', 429);
        }

        $user = Database::one('SELECT * FROM users WHERE username = ?', [$username]);
        $ok = $user !== null && password_verify($password, $user['password_hash']);

        Database::query(
            'INSERT INTO login_attempts (ip_address, username, attempted_at, succeeded) VALUES (?, ?, ?, ?)',
            [$ip, $username, gmdate('Y-m-d H:i:s'), $ok ? 1 : 0]
        );

        if (!$ok) {
            Response::error('invalid_credentials', 'ユーザー名またはパスワードが正しくありません', 401);
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        return [
            'id' => (int) $user['id'],
            'username' => $user['username'],
            'display_name' => $user['display_name'],
        ];
    }

    public static function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
        }
        session_destroy();
    }

    /** セッションユーザーを返す。未ログインなら null。 */
    public static function user(): ?array
    {
        self::startSession();
        if (empty($_SESSION['user_id'])) {
            return null;
        }
        return Database::one('SELECT id, username, display_name FROM users WHERE id = ?', [(int) $_SESSION['user_id']]);
    }

    public static function csrfToken(): string
    {
        self::startSession();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /** 状態変更リクエストのCSRFトークンを検証する（セッション認証時のみ） */
    public static function requireCsrf(): void
    {
        self::startSession();
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        $expected = $_SESSION['csrf_token'] ?? '';
        if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
            Response::error('csrf_mismatch', 'CSRFトークンが無効です。ページを再読み込みしてください。', 403);
        }
    }

    /** Bearer APIキーを検証し、キー情報を返す。無効なら null。 */
    public static function checkApiKey(): ?array
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($header === '' && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strtolower((string) $name) === 'authorization') {
                    $header = (string) $value;
                    break;
                }
            }
        }
        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return null;
        }
        $token = trim($m[1]);
        if ($token === '' || strlen($token) > 128) {
            return null;
        }
        $hash = hash('sha256', $token);
        $key = Database::one('SELECT * FROM api_keys WHERE key_hash = ? AND revoked_at IS NULL', [$hash]);
        if ($key) {
            Database::query('UPDATE api_keys SET last_used_at = ? WHERE id = ?', [Util::now(), $key['id']]);
            return $key;
        }
        // OAuth (MCP) 発行トークンも Bearer として有効。read/write/sync 全スコープ扱い
        $oauth = Database::one('SELECT client_id FROM oauth_tokens WHERE token = ?', [$hash]);
        if ($oauth) {
            return ['id' => 0, 'name' => 'oauth:' . substr((string) $oauth['client_id'], 0, 8), 'scopes' => 'read,write,sync'];
        }
        return null;
    }

    public static function apiKeyHasScope(array $key, string $scope): bool
    {
        $scopes = array_map('trim', explode(',', (string) $key['scopes']));
        return in_array($scope, $scopes, true);
    }

    /** 新しいAPIキーを発行する。平文キーはこの時だけ返る。 */
    public static function createApiKey(string $name, string $scopes): array
    {
        $token = 'sgm_' . bin2hex(random_bytes(24));
        Database::query(
            'INSERT INTO api_keys (name, key_prefix, key_hash, scopes, created_at) VALUES (?, ?, ?, ?, ?)',
            [$name, substr($token, 0, 10) . '…', hash('sha256', $token), $scopes, Util::now()]
        );
        return [
            'id' => (int) Database::pdo()->lastInsertId(),
            'name' => $name,
            'scopes' => $scopes,
            'token' => $token,
        ];
    }

    public static function changePassword(int $userId, string $current, string $new): void
    {
        $user = Database::one('SELECT * FROM users WHERE id = ?', [$userId]);
        if (!$user || !password_verify($current, $user['password_hash'])) {
            Response::error('invalid_credentials', '現在のパスワードが正しくありません', 400);
        }
        if (mb_strlen($new) < 8) {
            Response::error('weak_password', '新しいパスワードは8文字以上にしてください', 400);
        }
        Database::query(
            'UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?',
            [password_hash($new, PASSWORD_DEFAULT), Util::now(), $userId]
        );
    }
}
