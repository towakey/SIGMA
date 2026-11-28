<?php

declare(strict_types=1);

final class AttachmentController
{
    public static function list(array $params): void
    {
        Response::ok(['items' => AttachmentRepository::listAll([
            'kind' => $_GET['kind'] ?? null,
            'q' => $_GET['q'] ?? null,
        ])]);
    }

    public static function upload(array $params): void
    {
        if (empty($_FILES['file'])) {
            Response::error('validation_error', 'file フィールドでファイルを送信してください', 422);
        }
        $stored = AttachmentRepository::store($_FILES['file']);

        $itemId = trim((string) ($_POST['item_id'] ?? ''));
        if ($itemId !== '') {
            AttachmentRepository::link($stored['id'], $itemId);
        }
        Response::created($stored);
    }

    public static function file(array $params): void
    {
        $att = AttachmentRepository::get((string) $params['id']);
        if (!$att) {
            Response::error('not_found', 'ファイルが見つかりません', 404);
        }
        AttachmentRepository::stream($att, !empty($_GET['download']));
    }

    public static function delete(array $params): void
    {
        if (!AttachmentRepository::delete((string) $params['id'])) {
            Response::error('not_found', 'ファイルが見つかりません', 404);
        }
        Response::ok(['deleted' => true]);
    }

    public static function unlink(array $params): void
    {
        AttachmentRepository::unlink((string) $params['id'], (string) $params['itemId']);
        Response::ok(['unlinked' => true]);
    }
}
