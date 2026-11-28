<?php

declare(strict_types=1);

final class AuthController
{
    public static function input(): array
    {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') !== false) {
            $raw = file_get_contents('php://input');
            $decoded = json_decode((string) $raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return $_POST ?: [];
    }

    public static function login(array $params): void
    {
        $input = self::input();
        $username = trim((string) ($input['username'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        if ($username === '' || $password === '') {
            Response::error('validation_error', 'ユーザー名とパスワードを入力してください', 422);
        }
        $user = Auth::login($username, $password);
        Response::ok([
            'user' => $user,
            'csrf_token' => Auth::csrfToken(),
        ]);
    }

    public static function logout(array $params): void
    {
        Auth::logout();
        Response::ok(['logged_out' => true]);
    }

    public static function me(array $params): void
    {
        $user = Auth::user();
        Response::ok([
            'authenticated' => $user !== null,
            'user' => $user,
            'csrf_token' => $user ? Auth::csrfToken() : null,
        ]);
    }

    public static function changePassword(array $params): void
    {
        $user = Auth::user();
        $input = self::input();
        Auth::changePassword(
            (int) $user['id'],
            (string) ($input['current_password'] ?? ''),
            (string) ($input['new_password'] ?? '')
        );
        Response::ok(['changed' => true]);
    }

    public static function listApiKeys(array $params): void
    {
        $keys = Database::all('SELECT id, name, key_prefix, scopes, last_used_at, revoked_at, created_at FROM api_keys ORDER BY created_at DESC');
        Response::ok(['items' => $keys]);
    }

    public static function createApiKey(array $params): void
    {
        $input = self::input();
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            Response::error('validation_error', 'キー名を入力してください', 422);
        }
        $scopes = trim((string) ($input['scopes'] ?? 'read,write,sync'));
        if (!preg_match('/^[a-z,]+$/', $scopes)) {
            $scopes = 'read,write,sync';
        }
        $key = Auth::createApiKey(mb_substr($name, 0, 50, 'UTF-8'), $scopes);
        Response::created($key);
    }

    public static function revokeApiKey(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        Database::query('UPDATE api_keys SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL', [Util::now(), $id]);
        Response::ok(['revoked' => true]);
    }
}
