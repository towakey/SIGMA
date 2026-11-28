<?php

declare(strict_types=1);

final class AttachmentRepository
{
    private const MIME_BY_EXT = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'pdf' => 'application/pdf', 'txt' => 'text/plain', 'md' => 'text/plain',
        'csv' => 'text/csv', 'zip' => 'application/zip', 'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4',
    ];
    private const EXECUTABLE_MIMES = [
        'text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/javascript', 'text/javascript',
    ];

    private static function config(): array
    {
        static $config = null;
        if ($config === null) {
            $config = require SIGMA_ROOT . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'config.php';
        }
        return $config;
    }

    public static function uploadDir(): string
    {
        return self::config()['upload_dir'];
    }

    public static function get(string $id): ?array
    {
        return Database::one('SELECT * FROM attachments WHERE id = ?', [$id]);
    }

    public static function listForItem(string $itemId): array
    {
        return Database::all(
            'SELECT a.* FROM item_attachments ia JOIN attachments a ON a.id = ia.attachment_id
             WHERE ia.item_id = ? ORDER BY ia.sort_order, a.created_at',
            [$itemId]
        );
    }

    public static function listAll(array $filters): array
    {
        $where = '1=1';
        $params = [];
        if (!empty($filters['kind'])) {
            if ($filters['kind'] === 'image') {
                $where .= ' AND mime_type LIKE \'image/%\'';
            } elseif ($filters['kind'] === 'pdf') {
                $where .= ' AND mime_type = \'application/pdf\'';
            }
        }
        if (!empty($filters['q'])) {
            $where .= ' AND original_name LIKE ?';
            $params[] = '%' . str_replace(['%', '_'], ['\%', '\_'], (string) $filters['q']) . '%';
        }
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 100)));
        $rows = Database::all("SELECT * FROM attachments WHERE $where ORDER BY created_at DESC LIMIT $limit", $params);
        foreach ($rows as &$row) {
            $row['items'] = Database::all(
                'SELECT i.id, i.title, i.type FROM item_attachments ia JOIN items i ON i.id = ia.item_id
                 WHERE ia.attachment_id = ? AND i.deleted_at IS NULL',
                [$row['id']]
            );
        }
        unset($row);
        return $rows;
    }

    /** アップロードファイルを検証・保存し、メタデータを返す */
    public static function store(array $file): array
    {
        $config = self::config();
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $messages = [
                UPLOAD_ERR_INI_SIZE => 'ファイルサイズがサーバー上限を超えています',
                UPLOAD_ERR_FORM_SIZE => 'ファイルサイズが上限を超えています',
                UPLOAD_ERR_PARTIAL => 'アップロードが途中で中断されました',
                UPLOAD_ERR_NO_FILE => 'ファイルが選択されていません',
            ];
            Response::error('upload_error', $messages[$file['error']] ?? 'アップロードに失敗しました', 422);
        }
        $size = (int) $file['size'];
        if ($size <= 0 || $size > (int) $config['max_upload_bytes']) {
            Response::error('upload_error', 'ファイルサイズは ' . round($config['max_upload_bytes'] / 1048576) . 'MB 以内にしてください', 422);
        }

        $originalName = basename((string) $file['name']);
        if ($originalName === '' || mb_strlen($originalName, 'UTF-8') > 200) {
            $originalName = 'file';
        }
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!array_key_exists($ext, self::MIME_BY_EXT)) {
            Response::error('upload_error', 'このファイル形式（.' . $ext . '）はアップロードできません', 422);
        }

        $tmpPath = (string) $file['tmp_name'];
        if (!is_uploaded_file($tmpPath) && !is_file($tmpPath)) {
            Response::error('upload_error', 'アップロードファイルが見つかりません', 422);
        }

        $sha256 = hash_file('sha256', $tmpPath);
        $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
        $destPath = self::uploadDir() . DIRECTORY_SEPARATOR . $storedName;
        if (!move_uploaded_file($tmpPath, $destPath) && !rename($tmpPath, $destPath)) {
            if (!copy($tmpPath, $destPath)) {
                Response::error('upload_error', 'ファイルの保存に失敗しました', 500);
            }
        }

        $mime = self::detectMime($destPath, $ext);

        $id = Util::ulid();
        Database::query(
            'INSERT INTO attachments (id, original_name, stored_name, mime_type, size_bytes, sha256, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$id, $originalName, $storedName, $mime, $size, $sha256, Util::now()]
        );

        return [
            'id' => $id,
            'original_name' => $originalName,
            'mime_type' => $mime,
            'size_bytes' => $size,
            'created_at' => Util::now(),
        ];
    }

    private static function detectMime(string $path, string $ext): string
    {
        $detected = null;
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $detected = finfo_file($finfo, $path);
                finfo_close($finfo);
            }
        }
        $fallback = self::MIME_BY_EXT[$ext] ?? 'application/octet-stream';
        if (!$detected || $detected === 'application/octet-stream') {
            return $fallback;
        }
        // テキスト系の誤判定を緩和
        if (in_array($ext, ['txt', 'md', 'csv'], true)) {
            return self::MIME_BY_EXT[$ext];
        }
        return $detected;
    }

    /** 認証済み前提でファイルを配信する */
    public static function stream(array $attachment, bool $download = false): void
    {
        $path = self::uploadDir() . DIRECTORY_SEPARATOR . basename((string) $attachment['stored_name']);
        if (!is_file($path)) {
            Response::error('not_found', 'ファイル実体が見つかりません', 404);
        }
        $mime = (string) $attachment['mime_type'];
        $inline = !$download && !in_array($mime, self::EXECUTABLE_MIMES, true);

        $name = (string) $attachment['original_name'];
        $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
        $disposition = ($inline ? 'inline' : 'attachment')
            . '; filename="' . $ascii . '"'
            . "; filename*=UTF-8''" . rawurlencode($name);

        http_response_code(200);
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . $disposition);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
        readfile($path);
        exit;
    }

    public static function link(string $attachmentId, string $itemId): void
    {
        if (!Database::one('SELECT id FROM attachments WHERE id = ?', [$attachmentId])) {
            Response::error('not_found', '添付ファイルが見つかりません', 404);
        }
        if (!Database::one('SELECT id FROM items WHERE id = ?', [$itemId])) {
            Response::error('not_found', 'アイテムが見つかりません', 404);
        }
        Database::query(
            'INSERT OR IGNORE INTO item_attachments (item_id, attachment_id, sort_order) VALUES (?, ?, 0)',
            [$itemId, $attachmentId]
        );
    }

    public static function unlink(string $attachmentId, string $itemId): void
    {
        Database::query(
            'DELETE FROM item_attachments WHERE attachment_id = ? AND item_id = ?',
            [$attachmentId, $itemId]
        );
    }

    /** 完全削除。他アイテムから参照されている場合は紐付けのみ解除する。 */
    public static function delete(string $attachmentId): bool
    {
        $att = self::get($attachmentId);
        if (!$att) {
            return false;
        }
        $refs = (int) Database::value('SELECT COUNT(*) FROM item_attachments WHERE attachment_id = ?', [$attachmentId]);
        Database::query('DELETE FROM item_attachments WHERE attachment_id = ?', [$attachmentId]);
        Database::query('DELETE FROM attachments WHERE id = ?', [$attachmentId]);
        self::deletePhysical($att);
        return true;
    }

    public static function deletePhysical(array $attachment): void
    {
        $path = self::uploadDir() . DIRECTORY_SEPARATOR . basename((string) $attachment['stored_name']);
        if (is_file($path)) {
            @unlink($path);
        }
        Database::query('DELETE FROM attachments WHERE id = ?', [$attachment['id']]);
    }
}
