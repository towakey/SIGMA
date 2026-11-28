<?php

declare(strict_types=1);

final class Router
{
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $this->routes[] = [strtoupper($method), $pattern, $handler];
    }

    public function run(?string $resolvedPath = null): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method === 'HEAD') {
            $method = 'GET';
        }

        $path = $resolvedPath;
        if ($path === null) {
            $path = isset($_GET['path']) ? '/' . ltrim((string) $_GET['path'], '/') : null;
            if (!$path) {
                $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
                // /api/v1 プレフィックスを除去してルート相対パスに正規化
                $pos = strpos($uri, '/api');
                if ($pos !== false) {
                    $uri = substr($uri, $pos + 4);
                    if (str_starts_with($uri, '/v1')) {
                        $uri = substr($uri, 3);
                    }
                }
                $path = '/' . trim($uri, '/');
            }
            if ($path !== '/') {
                $path = rtrim($path, '/');
            }
        }

        foreach ($this->routes as [$routeMethod, $pattern, $handler]) {
            if ($routeMethod !== $method) {
                continue;
            }
            $regex = '#^' . preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
            if (!preg_match($regex, $path, $matches)) {
                continue;
            }
            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = rawurldecode((string) $value);
                }
            }
            $handler($params);
            return;
        }

        Response::error('not_found', 'エンドポイントが見つかりません: ' . $method . ' ' . $path, 404);
    }
}
