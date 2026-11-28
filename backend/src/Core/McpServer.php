<?php

declare(strict_types=1);

/**
 * MCP (Model Context Protocol) Streamable HTTP サーバー。
 * AI エージェントが SIGMA の機能を使うための JSON-RPC 2.0 エンドポイント。
 * 認証は Bearer APIキー。ツールごとに read/write スコープを要求する。
 * 設計は towakey/ai-memory の MCP 実装に倣う（共有サーバーで長時間占有しないSSE等）。
 */
final class McpServer
{
    /** ツール名 => 必要スコープ */
    private const TOOL_SCOPES = [
        'sigma_dashboard' => 'read',
        'sigma_search' => 'read',
        'sigma_list_items' => 'read',
        'sigma_get_item' => 'read',
        'sigma_list_tags' => 'read',
        'sigma_journal_read' => 'read',
        'sigma_create_item' => 'write',
        'sigma_update_item' => 'write',
        'sigma_delete_item' => 'write',
        'sigma_capture' => 'write',
        'sigma_journal_write' => 'write',
        'sigma_task_complete' => 'write',
        'sigma_habit_log' => 'write',
    ];

    private static array $apiKey;

    /** エントリポイント。出力して終了する。 */
    public static function handle(array $apiKey): void
    {
        self::$apiKey = $apiKey;
        $reqMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        if ($reqMethod === 'GET') {
            // GET は SSE 受信ストリーム。共有サーバーで長時間占有できないため短く保持して切断し、
            // クライアントの自動再接続に任せる（ai-memory と同じ方針）
            header('Content-Type: text/event-stream; charset=utf-8');
            header('Cache-Control: no-cache');
            header('X-Accel-Buffering: no');
            if (function_exists('apache_setenv')) {
                @apache_setenv('no-gzip', '1');
            }
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            echo ": stream open\n\n";
            flush();
            for ($i = 0; $i < 4; $i++) {
                sleep(5);
                if (connection_aborted()) {
                    exit;
                }
                echo ": keep-alive\n\n";
                flush();
            }
            exit;
        }

        if ($reqMethod !== 'POST') {
            header('Allow: GET, POST');
            self::error(null, -32600, 'method not allowed', 405);
        }

        $msg = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($msg)) {
            self::error(null, -32700, 'Parse error');
        }
        if ($msg === [] || array_is_list($msg)) {
            self::error(null, -32600, 'Invalid Request: batch not supported');
        }

        $method = $msg['method'] ?? null;
        $id = $msg['id'] ?? null;

        // 通知はレスポンスを返さない
        if (!array_key_exists('id', $msg) || (is_string($method) && str_starts_with($method, 'notifications/'))) {
            http_response_code(202);
            exit;
        }
        if (!is_string($method)) {
            self::error($id, -32600, 'Invalid Request');
        }

        switch ($method) {
            case 'initialize':
                self::initialize($id, $msg);
                break;
            case 'ping':
                self::result($id, new stdClass());
                break;
            case 'tools/list':
                self::result($id, ['tools' => self::tools()]);
                break;
            case 'tools/call':
                $name = $msg['params']['name'] ?? '';
                $args = $msg['params']['arguments'] ?? [];
                if (!is_array($args)) {
                    $args = [];
                }
                if (!is_string($name) || !isset(self::TOOL_SCOPES[$name])) {
                    self::error($id, -32601, 'Method not found');
                }
                $need = self::TOOL_SCOPES[$name];
                if (!Auth::apiKeyHasScope(self::$apiKey, $need)) {
                    self::result($id, self::text('このAPIキーには ' . $need . ' スコープがありません。SIGMA の設定画面でスコープを確認してください', true));
                }
                try {
                    self::result($id, self::callTool($name, $args));
                } catch (ApiError $e) {
                    $msgText = $e->getMessage();
                    if ($e->fields()) {
                        $msgText .= ': ' . json_encode($e->fields(), JSON_UNESCAPED_UNICODE);
                    }
                    self::result($id, self::text($msgText, true));
                } catch (Throwable $e) {
                    error_log('[SIGMA MCP] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
                    self::result($id, self::text('サーバー内部でエラーが発生しました', true));
                }
                break;
            default:
                self::error($id, -32601, 'Method not found');
        }
    }

    // ---------- JSON-RPC 共通 ----------

    private static function result($id, $result): void
    {
        self::jsonOut(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private static function error($id, int $code, string $message, int $httpStatus = 200): void
    {
        self::jsonOut(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], $httpStatus);
    }

    private static function jsonOut(array $data, int $status = 200): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    private static function text(string $text, bool $isError = false): array
    {
        $out = ['content' => [['type' => 'text', 'text' => $text]]];
        if ($isError) {
            $out['isError'] = true;
        }
        return $out;
    }

    private static function enc($data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    private static function data($data): array
    {
        return self::text(self::enc($data));
    }

    // ---------- initialize ----------

    private static function initialize($id, array $msg): void
    {
        // セッションIDは返すが検証はしない（ステートレス）。clientInfo は監査用に保存
        $sid = bin2hex(random_bytes(16));
        header('Mcp-Session-Id: ' . $sid);
        $ci = $msg['params']['clientInfo'] ?? null;
        $cname = is_array($ci) && isset($ci['name']) && is_string($ci['name']) && $ci['name'] !== ''
            ? mb_substr($ci['name'], 0, 100) : 'unknown';
        $cver = is_array($ci) && isset($ci['version']) && is_string($ci['version'])
            ? mb_substr($ci['version'], 0, 50) : null;
        try {
            Database::query(
                'INSERT INTO mcp_sessions (session_id, client_name, client_version, created_at) VALUES (?, ?, ?, ?)',
                [$sid, $cname, $cver, Util::now()]
            );
        } catch (Throwable $e) {
            // 監査ログの失敗で接続を妨げない
        }

        $supported = ['2025-06-18', '2025-03-26', '2024-11-05'];
        $requested = $msg['params']['protocolVersion'] ?? '';
        self::result($id, [
            'protocolVersion' => in_array($requested, $supported, true) ? $requested : '2025-06-18',
            'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => 'sigma', 'version' => '1.0.0'],
            'instructions' => self::instructions(),
        ]);
    }

    private static function instructions(): string
    {
        return <<<'EOT'
あなたは個人情報管理システム「SIGMA」に接続しています。メモ・日記・タスク・予定・習慣・連絡先・ブックマーク・Inbox を読み書きできます。

## アイテムの種別（type）
- inbox: 未整理のキャプチャ。sigma_capture でここに入る
- note: メモ・ナレッジ
- journal: 日記。1日1件で journal_date (YYYY-MM-DD) を持つ。専用ツール sigma_journal_read / sigma_journal_write を使う
- task: タスク。status は todo/doing/done、due_at に期限。完了は sigma_task_complete
- event: 予定。start_at / end_at を持つ（ISO8601。例: 2025-01-15T10:00:00+09:00）
- habit: 習慣。実行記録は sigma_habit_log。metadata.target_value（既定1）を日々の目標値とし、metadata.schedule_days (0=日〜6=土の配列) で曜日指定できる
- contact: 連絡先。metadata に email や phone などを入れる
- bookmark: URL のブックマーク。url フィールドに入れる

## 共通のしくみ
- 本文 body は Markdown。本文中に [[アイテム名]] と書くと双方向リンクが自動で張られる
- tags は文字列の配列で指定（存在しないタグは自動作成される）
- 削除はゴミ箱行き（復元可能）
- 優先度 priority は 0〜3、pinned はピン留め

## ルール
- パスワード・APIキー・トークン・秘密鍵は絶対に保存しない
- 書き込みはユーザーの言語（日本語）で。日付は YYYY-MM-DD を明記する
- 既存アイテムの更新では、まず sigma_get_item や sigma_search で現状を確認してから行う
- 「今日何かある？」「最近のメモは？」にはまず sigma_dashboard を使う
EOT;
    }

    // ---------- ツール定義 ----------

    private static function schema(array $properties, array $required = []): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required];
    }

    private static function tools(): array
    {
        $id = ['type' => 'string', 'description' => 'アイテムID'];
        $itemFields = [
            'type' => ['type' => 'string', 'enum' => ItemRepository::TYPES, 'description' => '種別'],
            'title' => ['type' => 'string', 'description' => 'タイトル'],
            'body' => ['type' => 'string', 'description' => '本文（Markdown）。[[タイトル]] で双方向リンク'],
            'status' => ['type' => 'string', 'description' => 'ステータス（task: todo/doing/done、その他: active/archived）'],
            'priority' => ['type' => 'integer', 'description' => '優先度 0〜3'],
            'pinned' => ['type' => 'boolean', 'description' => 'ピン留め'],
            'url' => ['type' => 'string', 'description' => 'URL（bookmark用。http(s)://）'],
            'journal_date' => ['type' => 'string', 'description' => '日記の日付 YYYY-MM-DD'],
            'start_at' => ['type' => 'string', 'description' => '開始日時 ISO8601（event用）'],
            'end_at' => ['type' => 'string', 'description' => '終了日時 ISO8601（event用）'],
            'due_at' => ['type' => 'string', 'description' => '期限日時 ISO8601（task用）'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'タグ名の配列'],
            'metadata' => ['type' => 'object', 'description' => '種別ごとの追加データ（habit: target_value/schedule_days、contact: email/phone 等）'],
        ];
        $createProps = $itemFields;
        unset($createProps['type']);

        return [
            [
                'name' => 'sigma_dashboard',
                'description' => '今日のダッシュボード。今日の予定・期限のタスク・今日の習慣と実行状況・Inbox件数・ピン留め・最近の更新を返します。「今日は何がある？」の最初に使ってください。',
                'inputSchema' => self::schema([]),
            ],
            [
                'name' => 'sigma_search',
                'description' => '全文検索。タイトル・本文・タグを横断して検索します。日本語も検索できます。',
                'inputSchema' => self::schema([
                    'query' => ['type' => 'string', 'description' => '検索語'],
                    'type' => ['type' => 'string', 'enum' => ItemRepository::TYPES, 'description' => '種別で絞り込み'],
                    'limit' => ['type' => 'integer', 'description' => '最大件数（既定30）'],
                ], ['query']),
            ],
            [
                'name' => 'sigma_list_items',
                'description' => 'アイテム一覧。種別・ステータス・タグで絞り込めます。全文検索が必要なら sigma_search を使ってください。',
                'inputSchema' => self::schema([
                    'type' => ['type' => 'string', 'enum' => ItemRepository::TYPES],
                    'status' => ['type' => 'string', 'description' => 'todo/doing/done/active/archived'],
                    'tag' => ['type' => 'string', 'description' => 'タグ名で絞り込み'],
                    'limit' => ['type' => 'integer', 'description' => '最大件数（既定30）'],
                    'sort' => ['type' => 'string', 'description' => 'updated_at/created_at/title/due_at/start_at'],
                    'order' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                ]),
            ],
            [
                'name' => 'sigma_get_item',
                'description' => 'アイテムの詳細。本文・タグ・双方向リンク・添付ファイル情報を含みます。',
                'inputSchema' => self::schema(['id' => $id], ['id']),
            ],
            [
                'name' => 'sigma_list_tags',
                'description' => 'タグ一覧を返します。',
                'inputSchema' => self::schema([]),
            ],
            [
                'name' => 'sigma_journal_read',
                'description' => '指定日の日記を読みます。',
                'inputSchema' => self::schema([
                    'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                ], ['date']),
            ],
            [
                'name' => 'sigma_create_item',
                'description' => 'アイテムを新規作成します。type は必須。Inbox への素早いメモには sigma_capture が便利です。',
                'inputSchema' => self::schema($itemFields, ['type']),
            ],
            [
                'name' => 'sigma_update_item',
                'description' => 'アイテムを部分更新します。指定したフィールドだけ更新されます。日時フィールドに空文字を渡すとクリアされます。',
                'inputSchema' => self::schema(array_merge(['id' => $id], $createProps), ['id']),
            ],
            [
                'name' => 'sigma_delete_item',
                'description' => 'アイテムをゴミ箱に移動します（復元可能）。',
                'inputSchema' => self::schema(['id' => $id], ['id']),
            ],
            [
                'name' => 'sigma_capture',
                'description' => 'Inbox に素早くキャプチャします。思いつきのメモやURLの一時保存に。複数行なら1行目がタイトル、全体が本文になります。',
                'inputSchema' => self::schema([
                    'text' => ['type' => 'string', 'description' => 'キャプチャするテキスト'],
                ], ['text']),
            ],
            [
                'name' => 'sigma_journal_write',
                'description' => '指定日の日記を書きます（無ければ作成）。mode=append で既存本文の末尾に追記、既定は置き換え。',
                'inputSchema' => self::schema([
                    'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'body' => ['type' => 'string', 'description' => '本文（Markdown）'],
                    'title' => ['type' => 'string', 'description' => 'タイトル（省略時は日付）'],
                    'mode' => ['type' => 'string', 'enum' => ['replace', 'append'], 'description' => 'replace=置き換え（既定）/ append=追記'],
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                ], ['date', 'body']),
            ],
            [
                'name' => 'sigma_task_complete',
                'description' => 'タスクを完了/未完にします。',
                'inputSchema' => self::schema([
                    'id' => $id,
                    'done' => ['type' => 'boolean', 'description' => 'true=完了（既定）、false=未完に戻す'],
                ], ['id']),
            ],
            [
                'name' => 'sigma_habit_log',
                'description' => '習慣の実行を記録します。value は実行量（既定1。metadata.target_value 以上で達成扱い）。',
                'inputSchema' => self::schema([
                    'id' => $id,
                    'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD（省略時は今日）'],
                    'value' => ['type' => 'number', 'description' => '実行量（既定1）'],
                    'note' => ['type' => 'string', 'description' => 'メモ'],
                ], ['id']),
            ],
        ];
    }

    // ---------- ツール実行 ----------

    private static function callTool(string $name, array $args): array
    {
        switch ($name) {
            case 'sigma_dashboard':
                return self::data(MiscController::dashboardData());

            case 'sigma_search':
                $q = trim((string) ($args['query'] ?? ''));
                if ($q === '') {
                    return self::text('query を指定してください', true);
                }
                $rows = Search::search($q, [
                    'type' => isset($args['type']) && in_array($args['type'], ItemRepository::TYPES, true) ? $args['type'] : null,
                    'limit' => (int) ($args['limit'] ?? 30),
                ]);
                $out = array_map(function ($r) {
                    $n = ItemRepository::normalize($r);
                    $n['snippet'] = $r['snippet'] ?? '';
                    unset($n['body'], $n['sync_version']);
                    return $n;
                }, $rows);
                return self::data(['count' => count($out), 'results' => $out]);

            case 'sigma_list_items':
                $filters = [
                    'type' => isset($args['type']) ? [$args['type']] : null,
                    'status' => $args['status'] ?? null,
                    'tag' => $args['tag'] ?? null,
                    'sort' => $args['sort'] ?? 'updated_at',
                    'order' => $args['order'] ?? 'desc',
                    'limit' => max(1, min(100, (int) ($args['limit'] ?? 30))),
                ];
                $items = ItemRepository::list(array_filter($filters, fn($v) => $v !== null));
                return self::data(['count' => count($items), 'items' => $items]);

            case 'sigma_get_item':
                $item = ItemRepository::detail((string) ($args['id'] ?? ''));
                if (!$item) {
                    return self::text('アイテムが見つかりません', true);
                }
                return self::data($item);

            case 'sigma_list_tags':
                return self::data(['tags' => TagRepository::list()]);

            case 'sigma_journal_read':
                $date = self::requireDate($args);
                if (!is_string($date)) {
                    return $date;
                }
                $row = Database::one(
                    'SELECT id FROM items WHERE type = \'journal\' AND journal_date = ? AND deleted_at IS NULL',
                    [$date]
                );
                if (!$row) {
                    return self::data(['exists' => false, 'journal_date' => $date, 'item' => null]);
                }
                return self::data(['exists' => true, 'journal_date' => $date, 'item' => ItemRepository::detail($row['id'])]);

            case 'sigma_create_item':
                [$values, $errors] = Validator::validate($args, ItemController::itemFields());
                Validator::abortIfErrors($errors);
                if (!isset($values['type'])) {
                    return self::text('type を指定してください', true);
                }
                return self::data(ItemRepository::create($values));

            case 'sigma_update_item':
                $idv = (string) ($args['id'] ?? '');
                if ($idv === '' || !Database::one('SELECT id FROM items WHERE id = ?', [$idv])) {
                    return self::text('アイテムが見つかりません', true);
                }
                [$values, $errors] = Validator::validate($args, ItemController::itemFields());
                Validator::abortIfErrors($errors);
                foreach (['start_at', 'end_at', 'due_at', 'completed_at', 'url', 'parent_id'] as $key) {
                    if (array_key_exists($key, $values) && $values[$key] === '') {
                        $values[$key] = null;
                    }
                }
                if (!$values) {
                    return self::text('更新するフィールドを指定してください', true);
                }
                return self::data(ItemRepository::update($idv, $values));

            case 'sigma_delete_item':
                if (!ItemRepository::delete((string) ($args['id'] ?? ''))) {
                    return self::text('アイテムが見つかりません', true);
                }
                return self::data(['deleted' => true, 'note' => 'ゴミ箱に移動しました（復元可能）']);

            case 'sigma_capture':
                $text = trim((string) ($args['text'] ?? ''));
                if ($text === '') {
                    return self::text('text を指定してください', true);
                }
                $lines = preg_split('/\r\n|\r|\n/', $text);
                $title = mb_substr((string) ($lines[0] ?? ''), 0, 300);
                $body = count($lines) > 1 ? $text : '';
                $item = ItemRepository::create(['type' => 'inbox', 'title' => $title, 'body' => $body]);
                return self::data($item);

            case 'sigma_journal_write':
                $date = self::requireDate($args);
                if (!is_string($date)) {
                    return $date;
                }
                $body = (string) ($args['body'] ?? '');
                if ($body === '') {
                    return self::text('body を指定してください', true);
                }
                $append = ($args['mode'] ?? 'replace') === 'append';
                $title = isset($args['title']) && is_string($args['title']) ? mb_substr($args['title'], 0, 300) : null;
                $row = Database::one(
                    'SELECT id FROM items WHERE type = \'journal\' AND journal_date = ? AND deleted_at IS NULL',
                    [$date]
                );
                if ($row) {
                    $values = [];
                    if ($append) {
                        $current = Database::one('SELECT body FROM items WHERE id = ?', [$row['id']]);
                        $existing = (string) ($current['body'] ?? '');
                        $values['body'] = $existing === '' ? $body : $existing . "\n\n" . $body;
                    } else {
                        $values['body'] = $body;
                    }
                    if ($title !== null) {
                        $values['title'] = $title;
                    }
                    if (isset($args['tags']) && is_array($args['tags'])) {
                        $values['tags'] = $args['tags'];
                    }
                    $item = ItemRepository::update($row['id'], $values);
                } else {
                    $item = ItemRepository::create([
                        'type' => 'journal',
                        'journal_date' => $date,
                        'title' => $title ?? $date,
                        'body' => $body,
                        'tags' => isset($args['tags']) && is_array($args['tags']) ? $args['tags'] : [],
                    ]);
                }
                return self::data(['exists' => true, 'journal_date' => $date, 'item' => $item]);

            case 'sigma_task_complete':
                $idv = (string) ($args['id'] ?? '');
                $existing = Database::one('SELECT id, type FROM items WHERE id = ? AND deleted_at IS NULL', [$idv]);
                if (!$existing) {
                    return self::text('アイテムが見つかりません', true);
                }
                if ($existing['type'] !== 'task') {
                    return self::text('このアイテムはタスクではありません', true);
                }
                $done = !array_key_exists('done', $args) || (bool) $args['done'];
                $item = ItemRepository::update($idv, ['status' => $done ? 'done' : 'todo']);
                return self::data($item);

            case 'sigma_habit_log':
                $idv = (string) ($args['id'] ?? '');
                $existing = Database::one('SELECT id, type FROM items WHERE id = ? AND deleted_at IS NULL', [$idv]);
                if (!$existing) {
                    return self::text('アイテムが見つかりません', true);
                }
                if ($existing['type'] !== 'habit') {
                    return self::text('このアイテムは習慣ではありません', true);
                }
                $date = isset($args['date']) ? Util::validDate((string) $args['date']) : null;
                if (isset($args['date']) && !$date) {
                    return self::text('date は YYYY-MM-DD 形式で指定してください', true);
                }
                $date = $date ?: date('Y-m-d');
                $value = isset($args['value']) && is_numeric($args['value']) ? (float) $args['value'] : 1.0;
                $note = isset($args['note']) && is_string($args['note']) ? mb_substr($args['note'], 0, 500) : '';
                $log = HabitRepository::upsertLog($idv, $date, $value, $note);
                return self::data($log);

            default:
                return self::text('不明なツールです', true);
        }
    }

    /** @return string|array 日付文字列、またはエラーレスポンス */
    private static function requireDate(array $args)
    {
        $date = Util::validDate((string) ($args['date'] ?? ''));
        if (!$date) {
            return self::text('date は YYYY-MM-DD 形式で指定してください', true);
        }
        return $date;
    }
}
