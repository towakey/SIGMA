<?php

declare(strict_types=1);

final class TagController
{
    public static function list(array $params): void
    {
        Response::ok(['items' => TagRepository::list()]);
    }

    public static function create(array $params): void
    {
        $input = AuthController::input();
        $tag = TagRepository::create((string) ($input['name'] ?? ''), (string) ($input['color'] ?? '#64748b'));
        Response::created($tag);
    }

    public static function update(array $params): void
    {
        $input = AuthController::input();
        if (!TagRepository::update((int) $params['id'], (string) ($input['name'] ?? ''), (string) ($input['color'] ?? '#64748b'))) {
            Response::error('not_found', 'タグが見つかりません', 404);
        }
        Response::ok(['updated' => true]);
    }

    public static function delete(array $params): void
    {
        TagRepository::delete((int) $params['id']);
        Response::ok(['deleted' => true]);
    }
}
