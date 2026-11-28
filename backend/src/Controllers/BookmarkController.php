<?php

declare(strict_types=1);

/**
 * ブックマーク用のURLメタデータ取得。SSRF対策:
 * - http/https のみ許可
 * - ホストがプライベート/ループバックIPに解決される場合は拒否
 * - リダイレクトは手動で最大3回まで検証しながら辿る
 */
final class BookmarkController
{
    private const MAX_REDIRECTS = 3;
    private const MAX_BYTES = 1048576; // 1MB

    public static function fetchMeta(array $params): void
    {
        $input = AuthController::input();
        $url = trim((string) ($input['url'] ?? ''));
        if (!preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            Response::error('validation_error', 'http(s):// で始まる正しいURLを指定してください', 422);
        }

        $html = null;
        $finalUrl = $url;
        for ($i = 0; $i <= self::MAX_REDIRECTS; $i++) {
            self::assertPublicUrl($finalUrl);
            [$status, $headers, $body] = self::fetch($finalUrl);
            if ($status >= 300 && $status < 400 && !empty($headers['location'])) {
                $next = self::resolveRedirect($finalUrl, $headers['location']);
                if (!$next) {
                    break;
                }
                $finalUrl = $next;
                continue;
            }
            if ($status >= 200 && $status < 300 && $body !== null) {
                $html = $body;
            }
            break;
        }

        if ($html === null) {
            Response::error('fetch_failed', 'ページの取得に失敗しました', 502);
        }

        $meta = self::parseHtml($html);
        Response::ok(array_merge($meta, ['final_url' => $finalUrl]));
    }

    private static function assertPublicUrl(string $url): void
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        if ($host === '') {
            Response::error('validation_error', 'URLのホストが不正です', 422);
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!Util::isPublicIp($host)) {
                Response::error('forbidden_url', 'プライベートネットワーク内のURLにはアクセスできません', 422);
            }
            return;
        }
        $records = dns_get_record($host, DNS_A + DNS_AAAA);
        if (!$records) {
            Response::error('fetch_failed', 'ホスト名を解決できませんでした', 502);
        }
        foreach ($records as $record) {
            $ip = $record['ip'] ?? ($record['ipv6'] ?? null);
            if ($ip !== null && !Util::isPublicIp($ip)) {
                Response::error('forbidden_url', 'プライベートネットワーク内のURLにはアクセスできません', 422);
            }
        }
    }

    /** @return array [status, headers, body|null] */
    private static function fetch(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'SIGMA-BookmarkFetcher/1.0',
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml'],
            CURLOPT_HEADER => true,
            CURLOPT_NOBODY => false,
        ]);
        $response = curl_exec($ch);
        $error = curl_errno($ch);
        if ($response === false || $error !== 0) {
            curl_close($ch);
            return [0, [], null];
        }
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $headerText = substr((string) $response, 0, $headerSize);
        $body = substr((string) $response, $headerSize, self::MAX_BYTES);

        $headers = [];
        foreach (explode("\n", $headerText) as $line) {
            if (preg_match('/^([^:]+):\s*(.+)$/', trim($line), $m)) {
                $headers[strtolower($m[1])] = trim($m[2]);
            }
        }
        // HTML以外は解析しない
        $contentType = $headers['content-type'] ?? '';
        if ($contentType !== '' && stripos($contentType, 'html') === false) {
            return [$status, $headers, null];
        }
        return [$status, $headers, $body];
    }

    private static function resolveRedirect(string $baseUrl, string $location): ?string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $base = parse_url($baseUrl);
        if (!$base || empty($base['host'])) {
            return null;
        }
        $scheme = $base['scheme'] ?? 'https';
        $port = isset($base['port']) ? ':' . $base['port'] : '';
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $scheme . '://' . $base['host'] . $port . $location;
        }
        $path = $base['path'] ?? '/';
        $dir = rtrim(dirname($path), '/') . '/';
        return $scheme . '://' . $base['host'] . $port . $dir . $location;
    }

    private static function parseHtml(string $html): array
    {
        $result = ['title' => null, 'description' => null, 'site_name' => null, 'image' => null];
        // マルチバイト対策: 先頭にXML宣言を差し込んでパース
        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return $result;
        }
        $xpath = new DOMXPath($doc);

        $titleNode = $xpath->query('//title')->item(0);
        if ($titleNode) {
            $result['title'] = trim(mb_substr($titleNode->textContent, 0, 300, 'UTF-8'));
        }
        foreach ($xpath->query('//meta') as $meta) {
            /** @var DOMElement $meta */
            $property = strtolower((string) $meta->getAttribute('property'));
            $name = strtolower((string) $meta->getAttribute('name'));
            $content = trim((string) $meta->getAttribute('content'));
            if ($content === '') {
                continue;
            }
            if ($property === 'og:title') {
                $result['title'] = mb_substr($content, 0, 300, 'UTF-8');
            } elseif ($property === 'og:description') {
                $result['description'] = mb_substr($content, 0, 500, 'UTF-8');
            } elseif ($property === 'og:site_name') {
                $result['site_name'] = mb_substr($content, 0, 200, 'UTF-8');
            } elseif ($property === 'og:image') {
                $result['image'] = mb_substr($content, 0, 2048, 'UTF-8');
            } elseif ($name === 'description' && $result['description'] === null) {
                $result['description'] = mb_substr($content, 0, 500, 'UTF-8');
            }
        }
        return $result;
    }
}
