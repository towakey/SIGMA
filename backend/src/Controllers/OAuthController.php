<?php

declare(strict_types=1);

/**
 * OAuth 2.0 サーバー（MCP クライアント向け）。
 * ChatGPT / Gemini / Claude / Muse 等の標準 OAuth 必須クライアントが
 * Dynamic Client Registration (RFC7591) + Authorization Code + PKCE で接続できるようにする。
 * 設計は towakey/ai-memory の実装に準拠。同意は SIGMA のユーザー名+パスワードで行う。
 */
final class OAuthController
{
    /** 未登録 client_id 用のリダイレクトホストのホワイトリスト（登録済みクライアントは登録値との完全一致） */
    private const REDIRECT_HOST_WHITELIST = [
        'gemini.google.com', 'accounts.google.com', 'oauth-redirect.googleusercontent.com',
        'chatgpt.com', 'chat.openai.com', 'claude.ai', 'localhost', '127.0.0.1',
    ];

    // ---------- URL 組み立て ----------

    /** [origin, basePath] を返す。basePath は /sigma 等（ルート設置なら空） */
    public static function baseParts(): array
    {
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $origin = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        foreach (['/oauth/', '/.well-known/', '/api/'] as $marker) {
            $pos = strpos($uri, $marker);
            if ($pos !== false) {
                return [$origin, substr($uri, 0, $pos)];
            }
        }
        return [$origin, ''];
    }

    public static function issuer(): string
    {
        [$origin, $base] = self::baseParts();
        return $origin . $base;
    }

    public static function resourceMetadataUrl(): string
    {
        return self::issuer() . '/.well-known/oauth-protected-resource';
    }

    public static function mcpUrl(): string
    {
        return self::issuer() . '/api/v1/mcp';
    }

    // ---------- .well-known メタデータ ----------

    public static function metadata(array $params): void
    {
        $issuer = self::issuer();
        $doc = [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/oauth/authorize',
            'token_endpoint' => $issuer . '/oauth/token',
            'registration_endpoint' => $issuer . '/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
        ];
        if (($params['which'] ?? '') === 'oauth-protected-resource') {
            $doc = [
                'resource' => self::mcpUrl(),
                'authorization_servers' => [$issuer],
                'bearer_methods_supported' => ['header'],
            ];
        }
        header('Access-Control-Allow-Origin: *');
        Response::json($doc);
    }

    // ---------- 動的クライアント登録 (RFC7591 最小実装) ----------

    public static function register(array $params): void
    {
        $body = json_decode((string) file_get_contents('php://input'), true);
        $uris = is_array($body) ? ($body['redirect_uris'] ?? null) : null;
        if (!is_array($uris) || $uris === [] || array_filter($uris, fn($u) => !is_string($u) || $u === '') !== []) {
            Response::json(['error' => 'invalid_client_metadata'], 400);
        }
        $name = isset($body['client_name']) && is_string($body['client_name']) ? mb_substr($body['client_name'], 0, 200) : null;
        $clientId = bin2hex(random_bytes(16));
        Database::query(
            'INSERT INTO oauth_clients (client_id, client_name, redirect_uris, created_at) VALUES (?, ?, ?, ?)',
            [$clientId, $name, json_encode(array_values($uris)), date('c')]
        );
        Response::json([
            'client_id' => $clientId,
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
        ], 201);
    }

    // ---------- 認可エンドポイント ----------

    private static function redirectAllowed(string $clientId, string $redirectUri): bool
    {
        $row = Database::one('SELECT redirect_uris FROM oauth_clients WHERE client_id = ?', [$clientId]);
        if ($row) {
            $uris = json_decode((string) $row['redirect_uris'], true);
            return is_array($uris) && in_array($redirectUri, $uris, true);
        }
        $host = parse_url($redirectUri, PHP_URL_HOST);
        return is_string($host) && in_array(strtolower($host), self::REDIRECT_HOST_WHITELIST, true);
    }

    public static function authorize(array $params): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method !== 'GET' && $method !== 'POST') {
            header('Allow: GET, POST');
            Response::json(['error' => 'method not allowed'], 405);
        }
        $p = $method === 'POST' ? $_POST : $_GET;
        $get = static function (string $k) use ($p): ?string {
            $v = $p[$k] ?? null;
            return is_string($v) && $v !== '' ? $v : null;
        };
        $clientId = $get('client_id');
        $redirectUri = $get('redirect_uri');
        $state = $get('state');
        $challenge = $get('code_challenge');
        $ccm = $get('code_challenge_method');

        if ($get('response_type') !== 'code') {
            self::errorPage('response_type must be "code"');
        }
        if ($clientId === null || $redirectUri === null) {
            self::errorPage('client_id and redirect_uri are required');
        }
        // PKCE は S256 のみ。method 省略は RFC7636 上 plain 扱いのため challenge がある場合も必須
        if ($ccm !== 'S256' && ($ccm !== null || $challenge !== null)) {
            self::errorPage('code_challenge_method must be S256');
        }
        if (!self::redirectAllowed($clientId, $redirectUri)) {
            self::errorPage('redirect_uri is not allowed');
        }

        $hidden = '';
        foreach (['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $redirectUri,
                  'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => $ccm] as $k => $v) {
            if ($v !== null) {
                $hidden .= '<input type="hidden" name="' . htmlspecialchars($k) . '" value="' . htmlspecialchars($v) . '">';
            }
        }

        if ($method === 'GET') {
            self::consentPage($clientId, $redirectUri, $hidden, null);
        }

        // 同意 = SIGMA の資格情報入力。CSRF は不要（パスワード入力が実質の認証）
        $username = (string) ($p['username'] ?? '');
        $password = (string) ($p['password'] ?? '');
        try {
            Auth::login($username, $password);
        } catch (ApiError $e) {
            self::consentPage($clientId, $redirectUri, $hidden, 'ユーザー名またはパスワードが正しくありません');
        }

        $code = bin2hex(random_bytes(32));
        Database::query(
            'INSERT INTO oauth_codes (code, client_id, redirect_uri, code_challenge, expires_at) VALUES (?, ?, ?, ?, ?)',
            [$code, $clientId, $redirectUri, $challenge, date('c', time() + 600)]
        );
        $sep = strpos($redirectUri, '?') === false ? '?' : '&';
        $loc = $redirectUri . $sep . 'code=' . rawurlencode($code);
        if ($state !== null) {
            $loc .= '&state=' . rawurlencode($state);
        }
        header('Location: ' . $loc, true, 302);
        exit;
    }

    // ---------- トークンエンドポイント ----------

    public static function token(array $params): void
    {
        $p = $_POST;
        if ($p === []) {
            $j = json_decode((string) file_get_contents('php://input'), true);
            if (is_array($j)) {
                $p = $j;
            }
        }
        if (($p['grant_type'] ?? null) !== 'authorization_code') {
            Response::json(['error' => 'unsupported_grant_type'], 400);
        }
        $code = $p['code'] ?? null;
        if (!is_string($code) || $code === '') {
            Response::json(['error' => 'invalid_grant'], 400);
        }
        $row = Database::one('SELECT client_id, redirect_uri, code_challenge, expires_at FROM oauth_codes WHERE code = ?', [$code]);
        // expires_at は date('c') 同士の文字列比較（同一タイムゾーン前提）
        $ok = $row !== null
            && $row['expires_at'] > date('c')
            && $row['client_id'] === ($p['client_id'] ?? null)
            && $row['redirect_uri'] === ($p['redirect_uri'] ?? null);
        if ($ok && $row['code_challenge'] !== null && $row['code_challenge'] !== '') {
            $verifier = $p['code_verifier'] ?? null;
            $ok = is_string($verifier) && hash_equals(
                (string) $row['code_challenge'],
                rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')
            );
        }
        if (!$ok) {
            Response::json(['error' => 'invalid_grant'], 400);
        }
        // 認証コードは使い回し禁止（検証成功後に削除）
        Database::query('DELETE FROM oauth_codes WHERE code = ?', [$code]);
        $token = bin2hex(random_bytes(32));
        Database::query(
            'INSERT INTO oauth_tokens (token, client_id, created_at) VALUES (?, ?, ?)',
            [hash('sha256', $token), $row['client_id'], date('c')]
        );
        // expires_in/refresh_token は省略（無期限扱い）
        Response::json(['access_token' => $token, 'token_type' => 'Bearer']);
    }

    // ---------- 同意画面 HTML ----------

    private static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    private static function consentPage(string $clientId, string $redirectUri, string $hidden, ?string $error): void
    {
        $host = parse_url($redirectUri, PHP_URL_HOST);
        $client = Database::one('SELECT client_name FROM oauth_clients WHERE client_id = ?', [$clientId]);
        $clientName = ($client && $client['client_name']) ? $client['client_name'] : $clientId;
        $err = $error === null ? '' : '<div class="flash">' . self::h($error) . '</div>';
        self::page('SIGMA への接続許可', '
<div class="inner">
  <div class="kv">アプリケーション<div>' . self::h($clientName) . '</div></div>
  <div class="kv">リダイレクト先ホスト<div class="host">' . self::h(is_string($host) ? $host : $redirectUri) . '</div></div>
  <p class="desc">このアプリケーションが SIGMA のメモ・日記・タスク・習慣などの読み書きを行えるようになります。<br>許可するには SIGMA のユーザー名とパスワードを入力してください。</p>
</div>' . $err . '
<form method="post" class="inner">' . $hidden . '
  <label>ユーザー名<input type="text" name="username" required autocomplete="username"></label>
  <label>パスワード<input type="password" name="password" required autocomplete="current-password"></label>
  <button type="submit">許可する</button>
  <p class="cancel">許可しない場合はこのページを閉じてください。</p>
</form>');
    }

    private static function errorPage(string $msg): void
    {
        self::page('エラー', '<div class="inner"><div class="flash">' . self::h($msg) . '</div></div>', 400);
    }

    private static function page(string $title, string $body, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . self::h($title) . ' | SIGMA</title><style>
body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;color:#c9d1d9;font:15px/1.7 system-ui,sans-serif;background:#0d1117}
.panel{width:min(440px,100%);background:#161b22;border:1px solid #30363d;border-radius:10px;overflow:hidden}
.stripe{height:6px;background:linear-gradient(90deg,#2f81f7,#a371f7)}
h1{margin:0;padding:18px 22px 4px;font-size:19px;color:#f0f6fc}
h1::before{content:"Σ ";color:#2f81f7}
.inner{padding:14px 22px}
.kv{margin:8px 0;font-size:12px;color:#8b949e;letter-spacing:.06em}
.kv div{font-size:15px;color:#c9d1d9;letter-spacing:0;margin-top:2px;word-break:break-all}
.kv .host{color:#f0883e;font-weight:600}
.desc{font-size:13px;color:#8b949e;margin:14px 0 4px}
.flash{margin:10px 22px;padding:10px 12px;background:rgba(248,81,73,.12);border:1px solid rgba(248,81,73,.4);border-radius:6px;color:#ff7b72;font-size:13px}
label{display:block;margin:12px 0 4px;font-size:13px;color:#8b949e}
input{width:100%;box-sizing:border-box;margin-top:4px;padding:9px 10px;background:#0d1117;border:1px solid #30363d;border-radius:6px;color:#f0f6fc;font-size:15px}
input:focus{outline:none;border-color:#2f81f7}
button{width:100%;margin-top:18px;padding:10px;background:#238636;border:none;border-radius:6px;color:#fff;font-size:15px;font-weight:600;cursor:pointer}
button:hover{background:#2ea043}
.cancel{font-size:12px;color:#6e7681;text-align:center;margin:12px 0 4px}
</style></head><body><div class="panel"><div class="stripe"></div><h1>' . self::h($title) . '</h1>' . $body . '</div></body></html>';
        exit;
    }
}
