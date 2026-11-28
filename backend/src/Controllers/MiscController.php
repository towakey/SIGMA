<?php

declare(strict_types=1);

final class MiscController
{
    private static function localToday(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
    }

    /** ローカル日付に対応するUTC日時範囲 [start, end) を返す */
    private static function utcRangeForLocalDate(string $localDate): array
    {
        $tz = new DateTimeZone(date_default_timezone_get());
        $start = new DateTimeImmutable($localDate . 'T00:00:00', $tz);
        $end = $start->add(new DateInterval('P1D'));
        return [
            $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    public static function dashboard(array $params): void
    {
        Response::ok(self::dashboardData());
    }

    public static function dashboardData(): array
    {
        $today = self::localToday();
        [$utcStart, $utcEnd] = self::utcRangeForLocalDate($today);
        $tomorrowLocal = (new DateTimeImmutable($today))->add(new DateInterval('P1D'))->format('Y-m-d');
        [$utcTomEnd] = self::utcRangeForLocalDate($tomorrowLocal);

        // 今日の予定: 開始が今日中、または期間が今日と重なるもの
        $events = Database::all(
            'SELECT * FROM items WHERE type = \'event\' AND deleted_at IS NULL
             AND start_at IS NOT NULL AND start_at < ? AND COALESCE(end_at, start_at) >= ?
             ORDER BY start_at LIMIT 20',
            [$utcEnd, $utcStart]
        );

        // 期限切れ・今日期限のタスク
        $tasksDue = Database::all(
            'SELECT * FROM items WHERE type = \'task\' AND deleted_at IS NULL
             AND status IN (\'todo\', \'doing\') AND due_at IS NOT NULL AND due_at < ?
             ORDER BY due_at LIMIT 30',
            [$utcEnd]
        );

        // 今日の習慣
        $habits = [];
        $habitRows = Database::all(
            'SELECT * FROM items WHERE type = \'habit\' AND deleted_at IS NULL AND status != \'archived\' ORDER BY title LIMIT 50'
        );
        foreach ($habitRows as $row) {
            $item = ItemRepository::normalize($row);
            if (!HabitRepository::isDueOn($item, $today)) {
                continue;
            }
            $log = HabitRepository::logForDate($row['id'], $today);
            $item['today_log'] = $log ? ['value' => (float) $log['value'], 'note' => $log['note']] : null;
            $item['target_value'] = (float) ($item['metadata']['target_value'] ?? 1);
            $habits[] = $item;
        }

        $inboxCount = (int) Database::value(
            'SELECT COUNT(*) FROM items WHERE type = \'inbox\' AND deleted_at IS NULL'
        );

        $pinned = Database::all(
            'SELECT * FROM items WHERE pinned = 1 AND deleted_at IS NULL ORDER BY updated_at DESC LIMIT 10'
        );
        $recent = Database::all(
            'SELECT * FROM items WHERE deleted_at IS NULL AND type NOT IN (\'inbox\') ORDER BY updated_at DESC LIMIT 8'
        );

        $normalize = fn(array $rows) => array_map(fn($r) => ItemRepository::normalize($r), $rows);

        return [
            'today' => $today,
            'events' => $normalize($events),
            'tasks_due' => $normalize($tasksDue),
            'habits' => $habits,
            'inbox_count' => $inboxCount,
            'pinned' => $normalize($pinned),
            'recent' => $normalize($recent),
        ];
    }

    /** AI-Memory / AIエージェント向けの現在コンテキスト */
    public static function aiContext(array $params): void
    {
        $today = self::localToday();
        [$utcStart, $utcEnd] = self::utcRangeForLocalDate($today);

        $fetch = fn(string $sql, array $p = []) => array_map(function ($r) {
            $r = ItemRepository::normalize($r);
            unset($r['sync_version']);
            return $r;
        }, Database::all($sql, $p));

        $context = [
            'generated_at' => Util::now(),
            'today' => $today,
            'events_today' => $fetch(
                'SELECT * FROM items WHERE type = \'event\' AND deleted_at IS NULL
                 AND start_at IS NOT NULL AND start_at < ? AND COALESCE(end_at, start_at) >= ?
                 AND ai_sync_policy != \'exclude\' ORDER BY start_at LIMIT 20',
                [$utcEnd, $utcStart]
            ),
            'tasks_open' => $fetch(
                'SELECT * FROM items WHERE type = \'task\' AND deleted_at IS NULL
                 AND status IN (\'todo\', \'doing\') AND ai_sync_policy != \'exclude\'
                 ORDER BY priority DESC, due_at IS NULL, due_at LIMIT 30'
            ),
            'pinned' => $fetch(
                'SELECT * FROM items WHERE pinned = 1 AND deleted_at IS NULL
                 AND ai_sync_policy != \'exclude\' ORDER BY updated_at DESC LIMIT 10'
            ),
            'recent_notes' => $fetch(
                'SELECT * FROM items WHERE type IN (\'note\', \'journal\') AND deleted_at IS NULL
                 AND ai_sync_policy != \'exclude\' ORDER BY updated_at DESC LIMIT 10'
            ),
        ];

        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q !== '') {
            $results = Search::search($q, ['limit' => 10]);
            $context['search_results'] = array_values(array_filter(array_map(function ($r) {
                if (($r['ai_sync_policy'] ?? 'default') === 'exclude') {
                    return null;
                }
                $r = ItemRepository::normalize($r);
                unset($r['sync_version']);
                return $r;
            }, $results)));
        }

        Response::ok($context);
    }

    /** AI-Memory 向け差分変更取得。since_version 以降のイベントを返す。 */
    public static function syncChanges(array $params): void
    {
        $since = max(0, (int) ($_GET['since_version'] ?? 0));
        $limit = max(1, min(200, (int) ($_GET['limit'] ?? 100)));

        $events = Database::all(
            'SELECT * FROM sync_events WHERE seq > ? ORDER BY seq LIMIT ' . $limit,
            [$since]
        );
        $items = [];
        foreach ($events as $event) {
            $item = null;
            if ($event['event_type'] !== 'deleted') {
                $row = Database::one('SELECT * FROM items WHERE id = ? AND deleted_at IS NULL', [$event['item_id']]);
                if ($row) {
                    $item = ItemRepository::normalize($row);
                }
            }
            if ($item && $item['ai_sync_policy'] === 'exclude') {
                $item = null; // exclude対象は内容を送らない
            }
            $items[] = [
                'seq' => (int) $event['seq'],
                'item_id' => $event['item_id'],
                'event_type' => $event['event_type'],
                'occurred_at' => $event['occurred_at'],
                'item' => $item,
            ];
        }
        $latest = (int) Database::value('SELECT COALESCE(MAX(seq), 0) FROM sync_events');
        Response::ok(['events' => $items, 'latest_seq' => $latest]);
    }

    /** 外部システム（AI-Memory）からのインポート。external_id で冪等。 */
    public static function syncImport(array $params): void
    {
        $input = AuthController::input();
        $provider = trim((string) ($input['provider'] ?? 'ai-memory'));
        if (!preg_match('/^[a-z0-9-]{1,40}$/', $provider)) {
            Response::error('validation_error', 'provider が不正です', 422);
        }
        $externalId = trim((string) ($input['external_id'] ?? ''));
        if ($externalId === '') {
            Response::error('validation_error', 'external_id は必須です', 422);
        }
        $type = (string) ($input['type'] ?? 'note');
        if (!in_array($type, ItemRepository::TYPES, true)) {
            $type = 'note';
        }
        $contentHash = hash('sha256', (string) ($input['title'] ?? '') . "\n" . (string) ($input['body'] ?? ''));

        $mapping = Database::one(
            'SELECT * FROM external_mappings WHERE provider = ? AND external_id = ?',
            [$provider, $externalId]
        );

        if ($mapping) {
            if ($mapping['content_hash'] === $contentHash) {
                Response::ok(['item_id' => $mapping['item_id'], 'action' => 'unchanged']);
            }
            $item = ItemRepository::update($mapping['item_id'], [
                'title' => (string) ($input['title'] ?? ''),
                'body' => (string) ($input['body'] ?? ''),
            ]);
            Database::query(
                'UPDATE external_mappings SET content_hash = ?, sync_status = \'synced\', last_synced_at = ? WHERE id = ?',
                [$contentHash, Util::now(), $mapping['id']]
            );
            Response::ok(['item_id' => $mapping['item_id'], 'action' => 'updated', 'item' => $item]);
        }

        $item = ItemRepository::create([
            'type' => $type,
            'title' => (string) ($input['title'] ?? ''),
            'body' => (string) ($input['body'] ?? ''),
            'url' => $input['url'] ?? null,
            'tags' => $input['tags'] ?? [],
        ]);
        Database::query(
            'INSERT INTO external_mappings (provider, item_id, external_id, content_hash, sync_status, last_synced_at)
             VALUES (?, ?, ?, ?, \'synced\', ?)',
            [$provider, $item['id'], $externalId, $contentHash, Util::now()]
        );
        Response::created(['item_id' => $item['id'], 'action' => 'created']);
    }

    /** 全データの JSON エクスポート */
    public static function exportJson(array $params): void
    {
        $items = array_map(function ($row) {
            $row = ItemRepository::normalize($row);
            $row['tags'] = TagRepository::forItem($row['id']);
            return $row;
        }, Database::all('SELECT * FROM items ORDER BY created_at'));

        $export = [
            'exported_at' => Util::now(),
            'app' => 'SIGMA',
            'version' => 1,
            'items' => $items,
            'tags' => TagRepository::list(),
            'item_links' => Database::all('SELECT * FROM item_links'),
            'habit_logs' => Database::all('SELECT * FROM habit_logs'),
            'attachments' => Database::all('SELECT id, original_name, mime_type, size_bytes, sha256, created_at FROM attachments'),
        ];
        $filename = 'sigma-export-' . gmdate('Ymd-His') . '.json';
        Response::raw(
            Util::jsonEncode($export),
            'application/json; charset=utf-8',
            ['Content-Disposition' => 'attachment; filename="' . $filename . '"']
        );
    }
}
