<?php

declare(strict_types=1);

final class TagRepository
{
    public static function list(): array
    {
        return Database::all(
            'SELECT t.*, (SELECT COUNT(*) FROM item_tags it JOIN items i ON i.id = it.item_id
              WHERE it.tag_id = t.id AND i.deleted_at IS NULL) AS item_count
             FROM tags t ORDER BY t.name COLLATE NOCASE'
        );
    }

    public static function forItem(string $itemId): array
    {
        return Database::all(
            'SELECT t.id, t.name, t.color FROM item_tags it JOIN tags t ON t.id = it.tag_id
             WHERE it.item_id = ? ORDER BY t.name COLLATE NOCASE',
            [$itemId]
        );
    }

    public static function create(string $name, string $color = '#64748b'): array
    {
        $name = trim(mb_substr($name, 0, 50, 'UTF-8'));
        if ($name === '') {
            Response::error('validation_error', 'タグ名が空です', 422);
        }
        $existing = Database::one('SELECT * FROM tags WHERE name = ?', [$name]);
        if ($existing) {
            Response::error('duplicate', '同名のタグが既に存在します', 409);
        }
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $color = '#64748b';
        }
        Database::query('INSERT INTO tags (name, color, created_at) VALUES (?, ?, ?)', [$name, $color, Util::now()]);
        return [
            'id' => (int) Database::pdo()->lastInsertId(),
            'name' => $name,
            'color' => $color,
        ];
    }

    public static function getOrCreate(string $name): int
    {
        $name = trim(mb_substr($name, 0, 50, 'UTF-8'));
        $existing = Database::one('SELECT id FROM tags WHERE name = ?', [$name]);
        if ($existing) {
            return (int) $existing['id'];
        }
        Database::query('INSERT INTO tags (name, color, created_at) VALUES (?, ?, ?)', [$name, '#64748b', Util::now()]);
        return (int) Database::pdo()->lastInsertId();
    }

    /** アイテムのタグを名前配列で置き換える */
    public static function setItemTags(string $itemId, array $tagNames): void
    {
        $names = [];
        foreach ($tagNames as $name) {
            if (!is_string($name)) {
                continue;
            }
            $name = trim($name);
            if ($name !== '') {
                $names[] = mb_substr($name, 0, 50, 'UTF-8');
            }
        }
        $names = array_unique($names);
        if (count($names) > 20) {
            $names = array_slice($names, 0, 20);
        }

        Database::query('DELETE FROM item_tags WHERE item_id = ?', [$itemId]);
        foreach ($names as $name) {
            $tagId = self::getOrCreate($name);
            Database::query('INSERT OR IGNORE INTO item_tags (item_id, tag_id) VALUES (?, ?)', [$itemId, $tagId]);
        }
    }

    public static function update(int $id, string $name, string $color): bool
    {
        $name = trim(mb_substr($name, 0, 50, 'UTF-8'));
        if ($name === '') {
            Response::error('validation_error', 'タグ名が空です', 422);
        }
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $color = '#64748b';
        }
        $stmt = Database::query('UPDATE tags SET name = ?, color = ? WHERE id = ?', [$name, $color, $id]);
        return $stmt->rowCount() > 0;
    }

    public static function delete(int $id): void
    {
        Database::query('DELETE FROM item_tags WHERE tag_id = ?', [$id]);
        Database::query('DELETE FROM tags WHERE id = ?', [$id]);
    }
}
