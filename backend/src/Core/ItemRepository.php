<?php

declare(strict_types=1);

final class ItemRepository
{
    public const TYPES = ['inbox', 'note', 'journal', 'task', 'event', 'habit', 'contact', 'bookmark'];

    /** DB行をAPIレスポンス用に正規化する */
    public static function normalize(array $row): array
    {
        $row['metadata'] = Util::jsonDecode($row['metadata_json'] ?? '{}');
        unset($row['metadata_json']);
        foreach (['pinned', 'priority', 'sync_version'] as $k) {
            if (isset($row[$k])) {
                $row[$k] = (int) $row[$k];
            }
        }
        return $row;
    }

    public static function get(string $id, bool $includeDeleted = false): ?array
    {
        $sql = 'SELECT * FROM items WHERE id = ?';
        if (!$includeDeleted) {
            $sql .= ' AND deleted_at IS NULL';
        }
        $row = Database::one($sql, [$id]);
        return $row ? self::normalize($row) : null;
    }

    /** タグ・リンク・添付を含む詳細を返す */
    public static function detail(string $id): ?array
    {
        $item = self::get($id, true);
        if (!$item) {
            return null;
        }
        $item['tags'] = TagRepository::forItem($id);
        $item['links'] = Database::all(
            'SELECT l.target_id AS id, i.title, i.type, i.deleted_at, l.relation_type
             FROM item_links l JOIN items i ON i.id = l.target_id
             WHERE l.source_id = ? ORDER BY i.updated_at DESC LIMIT 100',
            [$id]
        );
        $item['backlinks'] = Database::all(
            'SELECT l.source_id AS id, i.title, i.type, i.deleted_at, l.relation_type
             FROM item_links l JOIN items i ON i.id = l.source_id
             WHERE l.target_id = ? ORDER BY i.updated_at DESC LIMIT 100',
            [$id]
        );
        $item['attachments'] = Database::all(
            'SELECT a.id, a.original_name, a.mime_type, a.size_bytes, a.created_at
             FROM item_attachments ia JOIN attachments a ON a.id = ia.attachment_id
             WHERE ia.item_id = ? ORDER BY ia.sort_order, a.created_at',
            [$id]
        );
        return $item;
    }

    public static function list(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['include_deleted'])) {
            if (!empty($filters['trash'])) {
                $where[] = 'i.deleted_at IS NOT NULL';
            }
        } else {
            $where[] = 'i.deleted_at IS NULL';
        }
        if (!empty($filters['type'])) {
            $types = array_intersect((array) $filters['type'], self::TYPES);
            if ($types) {
                $placeholders = implode(',', array_fill(0, count($types), '?'));
                $where[] = "i.type IN ($placeholders)";
                foreach ($types as $t) {
                    $params[] = $t;
                }
            }
        }
        if (!empty($filters['status'])) {
            $where[] = 'i.status = ?';
            $params[] = (string) $filters['status'];
        }
        if (!empty($filters['pinned'])) {
            $where[] = 'i.pinned = 1';
        }
        if (!empty($filters['tag'])) {
            $where[] = 'EXISTS (
                SELECT 1 FROM item_tags it JOIN tags tg ON tg.id = it.tag_id
                WHERE it.item_id = i.id AND tg.name = ?
            )';
            $params[] = (string) $filters['tag'];
        }
        if (!empty($filters['q'])) {
            $tokens = Search::tokenize((string) $filters['q']);
            if ($tokens !== '') {
                $terms = array_filter(explode(' ', $tokens));
                $match = implode(' ', array_map(fn($t) => '"' . str_replace('"', '', $t) . '"', $terms));
                $where[] = 'i.id IN (SELECT item_id FROM items_fts WHERE items_fts MATCH ?)';
                $params[] = $match;
            }
        }
        if (!empty($filters['title_exact'])) {
            $where[] = 'i.title = ?';
            $params[] = (string) $filters['title_exact'];
        }
        if (!empty($filters['title_like'])) {
            $where[] = 'i.title LIKE ?';
            $params[] = '%' . str_replace(['%', '_'], ['\%', '\_'], (string) $filters['title_like']) . '%';
        }
        if (!empty($filters['start_from'])) {
            $where[] = 'i.start_at < ?';
            $params[] = (string) $filters['start_to'] ?? (string) $filters['start_from'];
        }
        if (!empty($filters['due_before'])) {
            $where[] = 'i.due_at IS NOT NULL AND i.due_at <= ?';
            $params[] = (string) $filters['due_before'];
        }

        $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $sortMap = [
            'updated_at' => 'i.updated_at',
            'created_at' => 'i.created_at',
            'due_at' => 'i.due_at',
            'start_at' => 'i.start_at',
            'title' => 'i.title',
            'journal_date' => 'i.journal_date',
        ];
        $sortKey = (string) ($filters['sort'] ?? 'updated_at');
        $sortCol = $sortMap[$sortKey] ?? 'i.updated_at';
        $order = strtolower((string) ($filters['order'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
        $nullsLast = "($sortCol IS NULL), ";

        $limit = max(1, min(200, (int) ($filters['limit'] ?? 50)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $sql = "SELECT i.* FROM items i $sqlWhere
                ORDER BY {$nullsLast}{$sortCol} {$order}, i.updated_at DESC
                LIMIT $limit OFFSET $offset";
        $rows = Database::all($sql, $params);

        // タグをまとめて付与
        if ($rows) {
            $ids = array_column($rows, 'id');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $tagRows = Database::all(
                "SELECT it.item_id, t.id, t.name, t.color FROM item_tags it
                 JOIN tags t ON t.id = it.tag_id WHERE it.item_id IN ($placeholders)",
                $ids
            );
            $tagMap = [];
            foreach ($tagRows as $tr) {
                $tagMap[$tr['item_id']][] = ['id' => (int) $tr['id'], 'name' => $tr['name'], 'color' => $tr['color']];
            }
            foreach ($rows as &$row) {
                $row = self::normalize($row);
                $row['tags'] = $tagMap[$row['id']] ?? [];
            }
            unset($row);
        }
        return $rows;
    }

    private static function validateDates(array &$values): void
    {
        foreach (['start_at', 'end_at', 'due_at', 'completed_at'] as $key) {
            if (array_key_exists($key, $values)) {
                if ($values[$key] === null || $values[$key] === '') {
                    $values[$key] = null;
                } else {
                    $iso = Util::utcIso((string) $values[$key]);
                    if ($iso === null) {
                        Response::error('validation_error', $key . ' の日時形式が不正です', 422);
                    }
                    $values[$key] = $iso;
                }
            }
        }
    }

    private static function checkJournalConflict(string $journalDate, ?string $excludeId): void
    {
        $sql = 'SELECT id FROM items WHERE type = \'journal\' AND journal_date = ? AND deleted_at IS NULL';
        $params = [$journalDate];
        if ($excludeId) {
            $sql .= ' AND id != ?';
            $params[] = $excludeId;
        }
        if (Database::one($sql, $params)) {
            Response::error('journal_conflict', '同じ日付の日記が既に存在します', 409);
        }
    }

    public static function create(array $values): array
    {
        self::validateDates($values);
        $type = (string) ($values['type'] ?? 'inbox');
        if (!in_array($type, self::TYPES, true)) {
            Response::error('validation_error', 'type が不正です', 422);
        }
        if ($type === 'journal') {
            $journalDate = $values['journal_date'] ?? date('Y-m-d');
            if (!Util::validDate((string) $journalDate)) {
                Response::error('validation_error', 'journal_date が不正です', 422);
            }
            self::checkJournalConflict((string) $journalDate, null);
            $values['journal_date'] = $journalDate;
        } else {
            $values['journal_date'] = isset($values['journal_date']) && Util::validDate((string) $values['journal_date'])
                ? $values['journal_date'] : null;
        }

        $id = Util::ulid();
        $now = Util::now();
        $syncPolicy = (string) ($values['ai_sync_policy'] ?? 'default');
        if (!in_array($syncPolicy, ['default', 'include', 'exclude'], true)) {
            $syncPolicy = 'default';
        }
        Database::pdo()->beginTransaction();
        try {
            Database::query(
                'INSERT INTO items (id, type, title, body, status, priority, pinned, url, journal_date,
                    start_at, end_at, due_at, completed_at, parent_id, metadata_json, ai_sync_policy,
                    sync_version, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)',
                [
                    $id, $type,
                    (string) ($values['title'] ?? ''),
                    (string) ($values['body'] ?? ''),
                    (string) ($values['status'] ?? ($type === 'task' ? 'todo' : 'active')),
                    (int) ($values['priority'] ?? 0),
                    (int) ($values['pinned'] ?? 0),
                    $values['url'] ?? null,
                    $values['journal_date'] ?? null,
                    $values['start_at'] ?? null,
                    $values['end_at'] ?? null,
                    $values['due_at'] ?? null,
                    $values['completed_at'] ?? null,
                    $values['parent_id'] ?? null,
                    (string) ($values['metadata'] ?? '{}'),
                    $syncPolicy,
                    $now, $now,
                ]
            );
            if (!empty($values['tags']) && is_array($values['tags'])) {
                TagRepository::setItemTags($id, $values['tags']);
            }
            self::recordEvent($id, 'created');
            Database::pdo()->commit();
        } catch (Throwable $e) {
            Database::pdo()->rollBack();
            throw $e;
        }

        $item = self::get($id);
        Search::indexItem(Database::one('SELECT * FROM items WHERE id = ?', [$id]));
        self::syncWikilinks($id, (string) ($values['body'] ?? ''));
        return $item;
    }

    public static function update(string $id, array $values): ?array
    {
        $existing = Database::one('SELECT * FROM items WHERE id = ?', [$id]);
        if (!$existing) {
            return null;
        }

        self::validateDates($values);

        $type = array_key_exists('type', $values) ? (string) $values['type'] : $existing['type'];
        if (!in_array($type, self::TYPES, true)) {
            Response::error('validation_error', 'type が不正です', 422);
        }
        $values['type'] = $type;

        if ($type === 'journal') {
            $journalDate = $values['journal_date'] ?? $existing['journal_date'] ?? date('Y-m-d');
            if (!Util::validDate((string) $journalDate)) {
                Response::error('validation_error', 'journal_date が不正です', 422);
            }
            self::checkJournalConflict((string) $journalDate, $id);
            $values['journal_date'] = $journalDate;
        } elseif ($existing['type'] === 'journal' && $type !== 'journal') {
            $values['journal_date'] = null;
        }

        // タスク完了状態の遷移に応じて completed_at を自動制御
        if (array_key_exists('status', $values) && $type === 'task') {
            if ($values['status'] === 'done' && $existing['status'] !== 'done' && !array_key_exists('completed_at', $values)) {
                $values['completed_at'] = Util::now();
            } elseif ($values['status'] !== 'done' && !array_key_exists('completed_at', $values)) {
                $values['completed_at'] = null;
            }
        }

        $updatable = [
            'type', 'title', 'body', 'status', 'priority', 'pinned', 'url', 'journal_date',
            'start_at', 'end_at', 'due_at', 'completed_at', 'parent_id', 'ai_sync_policy',
        ];
        $sets = [];
        $params = [];
        foreach ($updatable as $col) {
            if (array_key_exists($col, $values)) {
                $sets[] = "$col = ?";
                $params[] = $values[$col];
            }
        }
        if (array_key_exists('metadata', $values)) {
            $sets[] = 'metadata_json = ?';
            $params[] = (string) $values['metadata'];
        }

        $now = Util::now();
        Database::pdo()->beginTransaction();
        try {
            // メモ・日記は更新前スナップショットを保存
            if (in_array($existing['type'], ['note', 'journal'], true)
                && (array_key_exists('body', $values) || array_key_exists('title', $values))) {
                Database::query(
                    'INSERT INTO item_revisions (item_id, title, body, metadata_json, created_at) VALUES (?, ?, ?, ?, ?)',
                    [$id, $existing['title'], $existing['body'], $existing['metadata_json'], $now]
                );
                Database::query(
                    'DELETE FROM item_revisions WHERE item_id = ? AND id NOT IN (
                        SELECT id FROM item_revisions WHERE item_id = ? ORDER BY created_at DESC, id DESC LIMIT 20
                    )',
                    [$id, $id]
                );
            }

            if ($sets) {
                $sets[] = 'sync_version = sync_version + 1';
                $sets[] = 'updated_at = ?';
                $params[] = $now;
                $params[] = $id;
                Database::query('UPDATE items SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
            }

            if (array_key_exists('tags', $values) && is_array($values['tags'])) {
                TagRepository::setItemTags($id, $values['tags']);
            }
            self::recordEvent($id, 'updated');
            Database::pdo()->commit();
        } catch (Throwable $e) {
            Database::pdo()->rollBack();
            throw $e;
        }

        $fresh = Database::one('SELECT * FROM items WHERE id = ?', [$id]);
        Search::indexItem($fresh);
        if (array_key_exists('body', $values) || array_key_exists('type', $values)) {
            self::syncWikilinks($id, (string) $fresh['body']);
        }
        return self::normalize($fresh);
    }

    /** 論理削除。force=true で完全削除。 */
    public static function delete(string $id, bool $force = false): bool
    {
        $existing = Database::one('SELECT * FROM items WHERE id = ?', [$id]);
        if (!$existing) {
            return false;
        }
        if (!$force) {
            if ($existing['deleted_at'] !== null) {
                return true;
            }
            Database::query(
                'UPDATE items SET deleted_at = ?, sync_version = sync_version + 1, updated_at = ? WHERE id = ?',
                [Util::now(), Util::now(), $id]
            );
            self::recordEvent($id, 'deleted');
            return true;
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::query('DELETE FROM item_tags WHERE item_id = ?', [$id]);
            Database::query('DELETE FROM item_links WHERE source_id = ? OR target_id = ?', [$id, $id]);
            Database::query('DELETE FROM item_revisions WHERE item_id = ?', [$id]);
            Database::query('DELETE FROM habit_logs WHERE item_id = ?', [$id]);
            Database::query('DELETE FROM external_mappings WHERE item_id = ?', [$id]);
            // 添付: 他アイテムから参照されなくなった実体はファイルごと削除
            $orphans = Database::all(
                'SELECT a.* FROM attachments a
                 JOIN item_attachments ia ON ia.attachment_id = a.id
                 WHERE ia.item_id = ? AND NOT EXISTS (
                    SELECT 1 FROM item_attachments x WHERE x.attachment_id = a.id AND x.item_id != ?
                 )',
                [$id, $id]
            );
            Database::query('DELETE FROM item_attachments WHERE item_id = ?', [$id]);
            Database::query('DELETE FROM items WHERE id = ?', [$id]);
            foreach ($orphans as $att) {
                AttachmentRepository::deletePhysical($att);
            }
            Search::removeItem($id);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return true;
    }

    public static function restore(string $id): bool
    {
        $existing = Database::one('SELECT * FROM items WHERE id = ?', [$id]);
        if (!$existing || $existing['deleted_at'] === null) {
            return false;
        }
        Database::query(
            'UPDATE items SET deleted_at = NULL, sync_version = sync_version + 1, updated_at = ? WHERE id = ?',
            [Util::now(), $id]
        );
        $fresh = Database::one('SELECT * FROM items WHERE id = ?', [$id]);
        Search::indexItem($fresh);
        self::recordEvent($id, 'updated');
        return true;
    }

    public static function revisions(string $id): array
    {
        return Database::all(
            'SELECT id, item_id, title, LENGTH(body) AS body_length, created_at
             FROM item_revisions WHERE item_id = ? ORDER BY created_at DESC, id DESC LIMIT 20',
            [$id]
        );
    }

    /** リビジョンを現在の内容に復元する */
    public static function restoreRevision(string $itemId, int $revisionId): ?array
    {
        $revision = Database::one(
            'SELECT * FROM item_revisions WHERE id = ? AND item_id = ?',
            [$revisionId, $itemId]
        );
        if (!$revision) {
            return null;
        }
        return self::update($itemId, [
            'title' => $revision['title'],
            'body' => $revision['body'],
            'metadata' => $revision['metadata_json'],
        ]);
    }

    /** 本文中の [[タイトル]] を解析してリンクを同期する */
    private static function syncWikilinks(string $itemId, string $body): void
    {
        if (!preg_match_all('/\[\[([^\[\]|]{1,100})\]\]/u', $body, $m)) {
            Database::query('DELETE FROM item_links WHERE source_id = ? AND relation_type = \'related\'', [$itemId]);
            return;
        }
        Database::query('DELETE FROM item_links WHERE source_id = ? AND relation_type = \'related\'', [$itemId]);
        $titles = array_unique(array_filter(array_map(fn($t) => trim($t), $m[1])));
        foreach ($titles as $title) {
            $target = Database::one(
                'SELECT id FROM items WHERE title = ? AND deleted_at IS NULL AND id != ? ORDER BY updated_at DESC LIMIT 1',
                [$title, $itemId]
            );
            if ($target) {
                Database::query(
                    'INSERT OR IGNORE INTO item_links (source_id, target_id, relation_type, created_at) VALUES (?, ?, \'related\', ?)',
                    [$itemId, $target['id'], Util::now()]
                );
            }
        }
    }

    public static function recordEvent(string $itemId, string $eventType): void
    {
        Database::query(
            'INSERT INTO sync_events (item_id, event_type, occurred_at) VALUES (?, ?, ?)',
            [$itemId, $eventType, Util::now()]
        );
    }

    public static function addLink(string $sourceId, string $targetId, string $relationType = 'manual'): void
    {
        if ($sourceId === $targetId) {
            Response::error('validation_error', '自分自身にはリンクできません', 422);
        }
        foreach ([$sourceId, $targetId] as $id) {
            if (!Database::one('SELECT id FROM items WHERE id = ? AND deleted_at IS NULL', [$id])) {
                Response::error('not_found', 'リンク対象のアイテムが見つかりません', 404);
            }
        }
        if (!in_array($relationType, ['manual', 'reference', 'blocks', 'mentions'], true)) {
            $relationType = 'manual';
        }
        Database::query(
            'INSERT OR REPLACE INTO item_links (source_id, target_id, relation_type, created_at) VALUES (?, ?, ?, ?)',
            [$sourceId, $targetId, $relationType, Util::now()]
        );
    }

    public static function removeLink(string $sourceId, string $targetId): void
    {
        Database::query('DELETE FROM item_links WHERE source_id = ? AND target_id = ?', [$sourceId, $targetId]);
    }
}
