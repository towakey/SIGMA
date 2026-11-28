<?php

declare(strict_types=1);

final class Response
{
    /** JSON レスポンスを出力して終了する */
    public static function json(array $data, int $status = 200, array $headers = []): void
    {
        http_response_code($status);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            foreach ($headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function ok($data = null, array $extra = []): void
    {
        $payload = array_merge(['ok' => true], $extra);
        if ($data !== null) {
            $payload['data'] = $data;
        }
        self::json($payload, 200);
    }

    public static function created($data): void
    {
        self::json(['ok' => true, 'data' => $data], 201);
    }

    /** エラーレスポンス用の例外を投げる（終了しない。ハンドラがJSON化する） */
    public static function error(string $code, string $message, int $status = 400): void
    {
        throw new ApiError($code, $message, $status);
    }

    /** 任意コンテンツ（ファイルダウンロード等）を出力して終了する */
    public static function raw(string $content, string $contentType, array $headers = [], int $status = 200): void
    {
        http_response_code($status);
        if (!headers_sent()) {
            header('Content-Type: ' . $contentType);
            foreach ($headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        echo $content;
        exit;
    }
}
