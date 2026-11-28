<?php

declare(strict_types=1);

/**
 * 日本語対応の全文検索。
 * SQLite FTS5 unicode61 は空白区切り前提のため、CJK文字列を2-gram化したトークン列を
 * items_fts.body に格納し、クエリ側も同じ変換をして MATCH する。
 */
final class Search
{
    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = mb_convert_kana($text, 'asKV', 'UTF-8'); // 全角英数→半角、半角カナ→全角カナ
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** テキストを検索トークン列（ASCII単語 + CJKバイグラム）に変換する */
    public static function tokenize(string $text): string
    {
        $text = self::normalize($text);
        if ($text === '') {
            return '';
        }
        $tokens = [];

        // ASCII 英数単語
        if (preg_match_all('/[a-z0-9]+/i', $text, $m)) {
            foreach ($m[0] as $word) {
                $tokens[] = $word;
            }
        }

        // 非ASCII文字列をバイグラム化
        $cjkOnly = preg_replace('/[a-z0-9\s]+/i', ' ', $text);
        $cjkOnly = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $cjkOnly);
        $len = mb_strlen($cjkOnly, 'UTF-8');
        if ($len === 1) {
            $tokens[] = $cjkOnly;
        } elseif ($len > 1) {
            for ($i = 0; $i < $len - 1; $i++) {
                $tokens[] = mb_substr($cjkOnly, $i, 2, 'UTF-8');
            }
        }
        return implode(' ', array_unique($tokens));
    }

    public static function buildDoc(array $item): array
    {
        $meta = Util::jsonDecode($item['metadata_json'] ?? '{}');
        $metaText = '';
        if ($meta) {
            $flat = [];
            array_walk_recursive($meta, function ($v) use (&$flat) {
                if (is_scalar($v)) {
                    $flat[] = (string) $v;
                }
            });
            $metaText = implode(' ', $flat);
        }
        return [
            'title' => self::tokenize((string) ($item['title'] ?? '')),
            'body' => self::tokenize((string) ($item['body'] ?? '')),
            'metadata_text' => self::tokenize($metaText),
        ];
    }

    public static function indexItem(array $item): void
    {
        $doc = self::buildDoc($item);
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM items_fts WHERE item_id = ?')->execute([$item['id']]);
        $pdo->prepare('INSERT INTO items_fts (item_id, title, body, metadata_text) VALUES (?, ?, ?, ?)')
            ->execute([$item['id'], $doc['title'], $doc['body'], $doc['metadata_text']]);
    }

    public static function removeItem(string $itemId): void
    {
        Database::query('DELETE FROM items_fts WHERE item_id = ?', [$itemId]);
    }

    /** 全文検索してアイテム行を返す */
    public static function search(string $query, array $options = []): array
    {
        $tokens = self::tokenize($query);
        if ($tokens === '') {
            return [];
        }
        // FTS5 クエリインジェクション対策: トークンは二重引用符で囲み AND 結合
        $terms = array_filter(explode(' ', $tokens));
        $match = implode(' ', array_map(fn($t) => '"' . str_replace('"', '', $t) . '"', $terms));

        $limit = max(1, min(100, (int) ($options['limit'] ?? 30)));
        $type = $options['type'] ?? null;

        $sql = 'SELECT i.* FROM items i
                JOIN items_fts f ON f.item_id = i.id
                WHERE items_fts MATCH ?
                  AND i.deleted_at IS NULL';
        $params = [$match];
        if ($type) {
            $sql .= ' AND i.type = ?';
            $params[] = $type;
        }
        $sql .= ' ORDER BY bm25(items_fts) LIMIT ' . $limit;

        $rows = Database::all($sql, $params);
        foreach ($rows as &$row) {
            $row['snippet'] = self::snippet((string) $row['body'], $query);
        }
        unset($row);
        return $rows;
    }

    /** 検索語の周辺を抜粋する */
    public static function snippet(string $text, string $query, int $width = 120): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return '';
        }
        $normQuery = self::normalize($query);
        $pos = $normQuery !== '' ? mb_stripos($text, $normQuery, 0, 'UTF-8') : false;
        if ($pos === false && mb_strlen($normQuery, 'UTF-8') >= 2) {
            $pos = mb_stripos($text, mb_substr($normQuery, 0, 2, 'UTF-8'), 0, 'UTF-8');
        }
        if ($pos === false) {
            return mb_substr($text, 0, $width, 'UTF-8');
        }
        $start = max(0, $pos - 30);
        $prefix = $start > 0 ? '…' : '';
        $suffix = mb_strlen($text, 'UTF-8') > $start + $width ? '…' : '';
        return $prefix . mb_substr($text, $start, $width, 'UTF-8') . $suffix;
    }
}
