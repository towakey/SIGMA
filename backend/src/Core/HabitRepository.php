<?php

declare(strict_types=1);

final class HabitRepository
{
    /** 習慣ログを登録または更新する */
    public static function upsertLog(string $habitId, string $date, float $value, string $note = ''): array
    {
        if (!Util::validDate($date)) {
            Response::error('validation_error', '日付は YYYY-MM-DD 形式で指定してください', 422);
        }
        $habit = Database::one('SELECT * FROM items WHERE id = ? AND deleted_at IS NULL', [$habitId]);
        if (!$habit) {
            Response::error('not_found', '習慣が見つかりません', 404);
        }
        if ($habit['type'] !== 'habit') {
            // 種別が違う場合は習慣へ変換して扱う
            ItemRepository::update($habitId, ['type' => 'habit']);
        }
        Database::query(
            'INSERT INTO habit_logs (item_id, logged_date, value, note, created_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (item_id, logged_date) DO UPDATE SET value = excluded.value, note = excluded.note',
            [$habitId, $date, $value, mb_substr($note, 0, 500, 'UTF-8'), Util::now()]
        );
        ItemRepository::recordEvent($habitId, 'updated');
        Database::query('UPDATE items SET updated_at = ? WHERE id = ?', [Util::now(), $habitId]);
        return ['item_id' => $habitId, 'logged_date' => $date, 'value' => $value, 'note' => $note];
    }

    public static function deleteLog(string $habitId, string $date): bool
    {
        Database::query('DELETE FROM habit_logs WHERE item_id = ? AND logged_date = ?', [$habitId, $date]);
        Database::query('UPDATE items SET updated_at = ? WHERE id = ?', [Util::now(), $habitId]);
        return true;
    }

    /** 指定日にその習慣が対象かどうか */
    public static function isDueOn(array $habit, string $date): bool
    {
        $meta = is_array($habit['metadata'] ?? null) ? $habit['metadata'] : Util::jsonDecode($habit['metadata_json'] ?? '{}');
        $freq = $meta['frequency'] ?? 'daily';
        if ($freq === 'daily') {
            return true;
        }
        $dow = (int) (new DateTimeImmutable($date))->format('N'); // 1(月)〜7(日)
        if ($freq === 'weekdays') {
            return $dow <= 5;
        }
        if ($freq === 'weekend') {
            return $dow >= 6;
        }
        if ($freq === 'days' && !empty($meta['target_days']) && is_array($meta['target_days'])) {
            return in_array($dow, array_map('intval', $meta['target_days']), true);
        }
        return true;
    }

    public static function logForDate(string $habitId, string $date): ?array
    {
        return Database::one('SELECT * FROM habit_logs WHERE item_id = ? AND logged_date = ?', [$habitId, $date]);
    }

    /** ストリーク・直近ログ・達成率を集計する */
    public static function stats(string $habitId): array
    {
        $habit = ItemRepository::get($habitId);
        if (!$habit) {
            Response::error('not_found', '習慣が見つかりません', 404);
        }
        $tz = new DateTimeZone(date_default_timezone_get());
        $today = new DateTimeImmutable('today', $tz);
        $todayStr = $today->format('Y-m-d');

        $since = $today->sub(new DateInterval('P119D'))->format('Y-m-d');
        $rows = Database::all(
            'SELECT logged_date, value, note FROM habit_logs WHERE item_id = ? AND logged_date >= ? ORDER BY logged_date',
            [$habitId, $since]
        );
        $byDate = [];
        foreach ($rows as $r) {
            $byDate[$r['logged_date']] = ['value' => (float) $r['value'], 'note' => $r['note']];
        }

        // ストリーク計算: 対象日で未達成なら途切れる。今日未達は猶予。
        $meta = $habit['metadata'];
        $targetValue = (float) ($meta['target_value'] ?? 1);
        if ($targetValue <= 0) {
            $targetValue = 1;
        }
        $streak = 0;
        $cursor = $today;
        for ($i = 0; $i < 120; $i++) {
            $dateStr = $cursor->format('Y-m-d');
            if (!self::isDueOn($habit, $dateStr)) {
                $cursor = $cursor->sub(new DateInterval('P1D'));
                continue;
            }
            $log = $byDate[$dateStr] ?? null;
            $achieved = $log !== null && $log['value'] >= $targetValue;
            if ($achieved) {
                $streak++;
                $cursor = $cursor->sub(new DateInterval('P1D'));
                continue;
            }
            if ($dateStr === $todayStr) {
                // 今日はまだこれから
                $cursor = $cursor->sub(new DateInterval('P1D'));
                continue;
            }
            break;
        }

        // 直近30日の達成率（対象日ベース）
        $dueDays = 0;
        $doneDays = 0;
        $cursor = $today;
        for ($i = 0; $i < 30; $i++) {
            $dateStr = $cursor->format('Y-m-d');
            if (self::isDueOn($habit, $dateStr)) {
                $dueDays++;
                $log = $byDate[$dateStr] ?? null;
                if ($log !== null && $log['value'] >= $targetValue) {
                    $doneDays++;
                }
            }
            $cursor = $cursor->sub(new DateInterval('P1D'));
        }

        return [
            'streak' => $streak,
            'rate_30d' => $dueDays > 0 ? round($doneDays / $dueDays * 100) : null,
            'today' => $byDate[$todayStr] ?? null,
            'due_today' => self::isDueOn($habit, $todayStr),
            'logs' => $byDate,
            'target_value' => $targetValue,
            'unit' => $meta['unit'] ?? '回',
        ];
    }
}
