<?php

declare(strict_types=1);

final class SearchController
{
    public static function search(array $params): void
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q === '') {
            Response::ok(['items' => [], 'query' => '']);
        }
        $items = Search::search($q, [
            'type' => $_GET['type'] ?? null,
            'limit' => $_GET['limit'] ?? 30,
        ]);
        foreach ($items as &$item) {
            $item = ItemRepository::normalize($item);
        }
        unset($item);
        Response::ok(['items' => $items, 'query' => $q]);
    }
}
