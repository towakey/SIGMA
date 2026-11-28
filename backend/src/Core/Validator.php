<?php

declare(strict_types=1);

final class Validator
{
    /**
     * 入力配列をフィールド定義に従って検証・正規化する。
     * 定義例:
     *   'title' => ['type' => 'string', 'required' => true, 'max' => 200]
     *   'type'  => ['type' => 'enum', 'values' => [...], 'default' => 'inbox']
     *   'pinned'=> ['type' => 'bool']
     *   'due_at'=> ['type' => 'datetime']
     *   'journal_date' => ['type' => 'date']
     *   'metadata' => ['type' => 'metadata']
     *   'tags'  => ['type' => 'array']
     *
     * @return array [values, errors]
     */
    public static function validate(array $input, array $fields): array
    {
        $values = [];
        $errors = [];
        foreach ($fields as $name => $rule) {
            $present = array_key_exists($name, $input);
            $raw = $present ? $input[$name] : null;

            if (!$present || $raw === null) {
                if (!empty($rule['required'])) {
                    $errors[$name] = '必須項目です';
                    continue;
                }
                if (array_key_exists('default', $rule)) {
                    $values[$name] = $rule['default'];
                }
                continue;
            }

            switch ($rule['type'] ?? 'string') {
                case 'string':
                    if (!is_string($raw) && !is_numeric($raw)) {
                        $errors[$name] = '文字列で指定してください';
                        break;
                    }
                    $v = (string) $raw;
                    $max = $rule['max'] ?? 10000;
                    if (mb_strlen($v) > $max) {
                        $errors[$name] = $max . '文字以内で指定してください';
                        break;
                    }
                    $values[$name] = $v;
                    break;

                case 'int':
                    $filtered = filter_var($raw, FILTER_VALIDATE_INT);
                    if ($filtered === false) {
                        $errors[$name] = '整数で指定してください';
                        break;
                    }
                    if (isset($rule['min']) && $filtered < $rule['min']) {
                        $errors[$name] = $rule['min'] . '以上で指定してください';
                        break;
                    }
                    if (isset($rule['max']) && $filtered > $rule['max']) {
                        $errors[$name] = $rule['max'] . '以下で指定してください';
                        break;
                    }
                    $values[$name] = $filtered;
                    break;

                case 'bool':
                    $values[$name] = in_array($raw, [true, 1, '1', 'true'], true) ? 1 : 0;
                    break;

                case 'enum':
                    if (!in_array($raw, $rule['values'] ?? [], true)) {
                        $errors[$name] = '不正な値です';
                        break;
                    }
                    $values[$name] = $raw;
                    break;

                case 'datetime':
                    $v = Util::utcIso(is_string($raw) ? $raw : '');
                    if ($v === null) {
                        $errors[$name] = '日時の形式が不正です';
                        break;
                    }
                    $values[$name] = $v;
                    break;

                case 'date':
                    $v = Util::validDate(is_string($raw) ? $raw : '');
                    if ($v === null) {
                        $errors[$name] = '日付は YYYY-MM-DD 形式で指定してください';
                        break;
                    }
                    $values[$name] = $v;
                    break;

                case 'url':
                    $v = trim((string) $raw);
                    if (!preg_match('#^https?://#i', $v) || filter_var($v, FILTER_VALIDATE_URL) === false) {
                        $errors[$name] = 'URLの形式が不正です';
                        break;
                    }
                    if (mb_strlen($v) > 2048) {
                        $errors[$name] = 'URLが長すぎます';
                        break;
                    }
                    $values[$name] = $v;
                    break;

                case 'array':
                    if (!is_array($raw)) {
                        $errors[$name] = '配列で指定してください';
                        break;
                    }
                    $values[$name] = array_values($raw);
                    break;

                case 'metadata':
                    if (is_array($raw)) {
                        $encoded = Util::jsonEncode($raw);
                    } elseif (is_string($raw)) {
                        $decoded = json_decode($raw, true);
                        if ($raw !== '' && !is_array($decoded)) {
                            $errors[$name] = 'metadata はJSONオブジェクトで指定してください';
                            break;
                        }
                        $encoded = $raw === '' ? '{}' : $raw;
                    } else {
                        $errors[$name] = 'metadata の形式が不正です';
                        break;
                    }
                    if (strlen($encoded) > 20000) {
                        $errors[$name] = 'metadata が大きすぎます';
                        break;
                    }
                    $values[$name] = $encoded;
                    break;

                default:
                    $values[$name] = $raw;
            }
        }
        return [$values, $errors];
    }

    /** バリデーションエラーがあれば 422 レスポンスを返して終了する */
    public static function abortIfErrors(array $errors): void
    {
        if ($errors) {
            Response::json([
                'ok' => false,
                'error' => ['code' => 'validation_error', 'message' => '入力内容に誤りがあります', 'fields' => $errors],
            ], 422);
        }
    }
}
