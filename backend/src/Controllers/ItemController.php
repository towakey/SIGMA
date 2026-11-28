<?php

declare(strict_types=1);

final class ItemController
{
    private static function input(): array
    {
        return AuthController::input();
    }

    private static function itemFields(): array
    {
        return [
            'type' => ['type' => 'enum', 'values' => ItemRepository::TYPES],
            'title' => ['type' => 'string', 'max' => 300],
            'body' => ['type' => 'string', 'max' => 200000],
            'status' => ['type' => 'string', 'max' => 20],
            'priority' => ['type' => 'int', 'min' => 0, 'max' => 3],
            'pinned' => ['type' => 'bool'],
            'url' => ['type' => 'string', 'max' => 2048],
            'journal_date' => ['type' => 'date'],
            'start_at' => ['type' => 'string', 'max' => 40],
            'end_at' => ['type' => 'string', 'max' => 40],
            'due_at' => ['type' => 'string', 'max' => 40],
            'completed_at' => ['type' => 'string', 'max' => 40],
            'parent_id' => ['type' => 'string', 'max' => 40],
            'metadata' => ['type' => 'metadata'],
            'ai_sync_policy' => ['type' => 'enum', 'values' => ['default', 'include', 'exclude']],
            'tags' => ['type' => 'array'],
        ];
    }

    public static function list(array $params): void
    {
        $filters = [
            'type' => isset($_GET['type']) ? explode(',', (string) $_GET['type']) : null,
            'status' => $_GET['status'] ?? null,
            'tag' => $_GET['tag'] ?? null,
            'q' => $_GET['q'] ?? null,
            'pinned' => isset($_GET['pinned']) && $_GET['pinned'] !== '' ? (int) $_GET['pinned'] : null,
            'title_exact' => $_GET['title_exact'] ?? null,
            'title_like' => $_GET['title_like'] ?? null,
            'sort' => $_GET['sort'] ?? null,
            'order' => $_GET['order'] ?? null,
            'limit' => $_GET['limit'] ?? null,
            'offset' => $_GET['offset'] ?? null,
            'trash' => !empty($_GET['trash']),
            'include_deleted' => !empty($_GET['trash']),
        ];
        $items = ItemRepository::list(array_filter($filters, fn($v) => $v !== null));
        Response::ok(['items' => $items]);
    }

    public static function create(array $params): void
    {
        [$values, $errors] = Validator::validate(self::input(), self::itemFields());
        Validator::abortIfErrors($errors);
        if (!isset($values['type'])) {
            $values['type'] = 'inbox';
        }
        $item = ItemRepository::create($values);
        Response::created($item);
    }

    public static function show(array $params): void
    {
        $item = ItemRepository::detail((string) $params['id']);
        if (!$item) {
            Response::error('not_found', 'アイテムが見つかりません', 404);
        }
        Response::ok($item);
    }

    public static function update(array $params): void
    {
        $id = (string) $params['id'];
        if (!Database::one('SELECT id FROM items WHERE id = ?', [$id])) {
            Response::error('not_found', 'アイテムが見つかりません', 404);
        }
        [$values, $errors] = Validator::validate(self::input(), self::itemFields());
        Validator::abortIfErrors($errors);

        // 日時フィールドの明示的クリア（空文字→null）
        foreach (['start_at', 'end_at', 'due_at', 'completed_at', 'url', 'parent_id'] as $key) {
            if (array_key_exists($key, $values) && $values[$key] === '') {
                $values[$key] = null;
            }
        }
        if (array_key_exists('url', $values) && $values['url'] !== null && !preg_match('#^https?://#i', (string) $values['url'])) {
            Response::json(['ok' => false, 'error' => ['code' => 'validation_error', 'message' => '入力内容に誤りがあります', 'fields' => ['url' => 'http(s):// で始まるURLを指定してください']]], 422);
        }

        $item = ItemRepository::update($id, $values);
        Response::ok($item);
    }

    public static function delete(array $params): void
    {
        $force = !empty($_GET['force']);
        if (!ItemRepository::delete((string) $params['id'], $force)) {
            Response::error('not_found', 'アイテムが見つかりません', 404);
        }
        Response::ok(['deleted' => true, 'force' => $force]);
    }

    public static function restore(array $params): void
    {
        if (!ItemRepository::restore((string) $params['id'])) {
            Response::error('not_found', '復元対象が見つかりません', 404);
        }
        Response::ok(['restored' => true]);
    }

    public static function revisions(array $params): void
    {
        Response::ok(['items' => ItemRepository::revisions((string) $params['id'])]);
    }

    public static function restoreRevision(array $params): void
    {
        $item = ItemRepository::restoreRevision((string) $params['id'], (int) $params['revId']);
        if (!$item) {
            Response::error('not_found', 'リビジョンが見つかりません', 404);
        }
        Response::ok($item);
    }

    public static function addLink(array $params): void
    {
        $input = self::input();
        $targetId = trim((string) ($input['target_id'] ?? ''));
        if ($targetId === '') {
            Response::error('validation_error', 'target_id を指定してください', 422);
        }
        ItemRepository::addLink((string) $params['id'], $targetId, (string) ($input['relation_type'] ?? 'manual'));
        Response::ok(['linked' => true]);
    }

    public static function removeLink(array $params): void
    {
        ItemRepository::removeLink((string) $params['id'], (string) $params['targetId']);
        Response::ok(['unlinked' => true]);
    }

    // ---- 日記 ----

    public static function journalGet(array $params): void
    {
        $date = Util::validDate((string) $params['date']);
        if (!$date) {
            Response::error('validation_error', '日付は YYYY-MM-DD 形式で指定してください', 422);
        }
        $row = Database::one(
            'SELECT id FROM items WHERE type = \'journal\' AND journal_date = ? AND deleted_at IS NULL',
            [$date]
        );
        if (!$row) {
            Response::ok([
                'exists' => false,
                'journal_date' => $date,
                'item' => null,
            ]);
        }
        Response::ok([
            'exists' => true,
            'journal_date' => $date,
            'item' => ItemRepository::detail($row['id']),
        ]);
    }

    public static function journalPut(array $params): void
    {
        $date = Util::validDate((string) $params['date']);
        if (!$date) {
            Response::error('validation_error', '日付は YYYY-MM-DD 形式で指定してください', 422);
        }
        $input = self::input();
        $body = array_key_exists('body', $input) ? (string) $input['body'] : null;
        $title = array_key_exists('title', $input) ? (string) $input['title'] : null;

        $row = Database::one(
            'SELECT id FROM items WHERE type = \'journal\' AND journal_date = ? AND deleted_at IS NULL',
            [$date]
        );
        if ($row) {
            $values = [];
            if ($body !== null) {
                $values['body'] = $body;
            }
            if ($title !== null) {
                $values['title'] = $title;
            }
            if (array_key_exists('tags', $input) && is_array($input['tags'])) {
                $values['tags'] = $input['tags'];
            }
            $item = $values ? ItemRepository::update($row['id'], $values) : ItemRepository::get($row['id']);
        } else {
            $item = ItemRepository::create([
                'type' => 'journal',
                'journal_date' => $date,
                'title' => $title ?? $date,
                'body' => $body ?? '',
                'tags' => $input['tags'] ?? [],
            ]);
        }
        Response::ok(['exists' => true, 'journal_date' => $date, 'item' => $item]);
    }

    // ---- 習慣 ----

    public static function habitLog(array $params): void
    {
        $input = self::input();
        $date = Util::validDate((string) ($input['date'] ?? '')) ?: date('Y-m-d');
        $value = isset($input['value']) && is_numeric($input['value']) ? (float) $input['value'] : 1.0;
        $note = (string) ($input['note'] ?? '');
        $log = HabitRepository::upsertLog((string) $params['id'], $date, $value, $note);
        Response::ok($log);
    }

    public static function habitLogDelete(array $params): void
    {
        $date = Util::validDate((string) $params['date']);
        if (!$date) {
            Response::error('validation_error', '日付は YYYY-MM-DD 形式で指定してください', 422);
        }
        HabitRepository::deleteLog((string) $params['id'], $date);
        Response::ok(['deleted' => true]);
    }

    public static function habitStats(array $params): void
    {
        Response::ok(HabitRepository::stats((string) $params['id']));
    }
}
