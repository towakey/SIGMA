<?php
/**
 * SIGMA SPA シェル
 * すべての非API・非静的ファイルリクエストはここにフォールバックする。
 */
declare(strict_types=1);

$script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
$base = str_replace('\\', '/', (string) dirname($script));
$base = rtrim($base, '/');
if ($base === '/' || $base === '.') {
    $base = '';
}
$config = [
    'base' => $base,
    'apiBase' => $base . '/api/v1',
    'version' => '0.1.0',
];
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title>SIGMA</title>
<link rel="stylesheet" href="<?= htmlspecialchars($base) ?>/assets/css/app.css">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Ctext y='0.9em' font-size='90'%3E%CE%A3%3C/text%3E%3C/svg%3E">
</head>
<body>
<div id="app"></div>
<script>
window.__SIGMA__ = <?= json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="<?= htmlspecialchars($base) ?>/assets/js/lib/vue.global.prod.js"></script>
<script src="<?= htmlspecialchars($base) ?>/assets/js/lib/marked.min.js"></script>
<script src="<?= htmlspecialchars($base) ?>/assets/js/lib/purify.min.js"></script>
<script src="<?= htmlspecialchars($base) ?>/assets/js/icons.js"></script>
<script src="<?= htmlspecialchars($base) ?>/assets/js/api.js"></script>
<script src="<?= htmlspecialchars($base) ?>/assets/js/util.js"></script>
<script src="<?= htmlspecialchars($base) ?>/assets/js/components.js"></script>
<script src="<?= htmlspecialchars($base) ?>/assets/js/views.js"></script>
<script src="<?= htmlspecialchars($base) ?>/assets/js/main.js"></script>
</body>
</html>
