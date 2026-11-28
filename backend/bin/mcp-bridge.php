<?php

declare(strict_types=1);

/**
 * MCP stdio ブリッジ。
 * stdio しか対応しない MCP クライアント（例: Claude Desktop のローカルサーバー設定）から
 * SIGMA の Streamable HTTP エンドポイントへ JSON-RPC を中継する。
 *
 * 使い方（クライアントの MCP 設定例）:
 *   {
 *     "command": "php",
 *     "args": ["C:/xampp/htdocs/SIGMA/backend/bin/mcp-bridge.php"],
 *     "env": {
 *       "SIGMA_MCP_URL": "https://example.com/api/v1/mcp",
 *       "SIGMA_API_KEY": "sgm_..."
 *     }
 *   }
 *
 * MCP stdio フレーミング: 1 メッセージ = 1 行の JSON。
 */

if (php_sapi_name() !== 'cli') {
    fwrite(STDERR, "mcp-bridge は CLI 専用です\n");
    exit(1);
}

$url = getenv('SIGMA_MCP_URL') ?: '';
$key = getenv('SIGMA_API_KEY') ?: '';
if ($url === '' || $key === '') {
    fwrite(STDERR, "SIGMA_MCP_URL と SIGMA_API_KEY を環境変数で指定してください\n");
    exit(1);
}
if (!preg_match('#^https?://#i', $url)) {
    fwrite(STDERR, "SIGMA_MCP_URL は http(s):// で始まる必要があります\n");
    exit(1);
}

$forward = function (string $line) use ($url, $key): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $line,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
            'Authorization: Bearer ' . $key,
        ],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false || $body === '') {
        if ($err !== '') {
            fwrite(STDERR, "[mcp-bridge] HTTP error: {$err}\n");
        }
        // 202 (通知) 等はレスポンス不要
        return null;
    }
    // SSE 形式で返ってきた場合は data: 行を取り出す
    if (str_starts_with(ltrim($body), 'event:') || str_contains($body, "\ndata:")) {
        $json = '';
        foreach (preg_split('/\r\n|\r|\n/', $body) as $l) {
            if (str_starts_with($l, 'data:')) {
                $json .= substr($l, 5);
            }
        }
        $json = trim($json);
        return $json !== '' ? $json : null;
    }
    return trim((string) $body);
};

// stdout をバッファリングさせない
while (ob_get_level() > 0) {
    ob_end_clean();
}

$stdin = fopen('php://stdin', 'r');
if ($stdin === false) {
    exit(1);
}

while (($line = fgets($stdin)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }
    $response = $forward($line);
    if ($response !== null) {
        fwrite(STDOUT, $response . "\n");
        fflush(STDOUT);
    }
}
exit(0);
