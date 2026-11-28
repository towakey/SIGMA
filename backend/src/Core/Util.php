<?php

declare(strict_types=1);

final class Util
{
    private const CROCKFORD = '0123456789abcdefghjkmnpqrstvwxyz';

    /** ULID (lowercase Crockford Base32, 26 chars) を生成する */
    public static function ulid(): string
    {
        $time = (int) (microtime(true) * 1000);
        $chars = '';
        // 48bit timestamp -> 10 chars
        for ($i = 9; $i >= 0; $i--) {
            $chars = self::CROCKFORD[$time & 31] . $chars;
            $time = intdiv($time, 32);
        }
        // 80bit randomness -> 16 chars
        $rand = random_bytes(10);
        $bits = 0;
        $bitCount = 0;
        for ($i = 0; $i < 16; $i++) {
            if ($bitCount < 5) {
                $bytePos = intdiv($i * 5, 8);
                $bits = ord($rand[$bytePos]);
                $bitCount = 8;
            }
            $chars .= self::CROCKFORD[$bits & 31];
            $bits >>= 5;
            $bitCount -= 5;
        }
        return $chars;
    }

    public static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }

    /** 入力文字列を UTC の ISO8601 (Y-m-d\TH:i:s\Z) に正規化する。解釈不能なら null。 */
    public static function utcIso(?string $input): ?string
    {
        $input = trim((string) $input);
        if ($input === '') {
            return null;
        }
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $input)) {
                $normalized = str_replace(' ', 'T', $input);
                if (!preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $normalized)) {
                    $normalized .= 'Z';
                }
                $dt = new DateTimeImmutable($normalized);
                return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $input)) {
                $dt = new DateTimeImmutable($input . 'T00:00:00Z');
                return $dt->format('Y-m-d\TH:i:s\Z');
            }
            $ts = strtotime($input);
            if ($ts === false) {
                return null;
            }
            return gmdate('Y-m-d\TH:i:s\Z', $ts);
        } catch (Throwable $e) {
            return null;
        }
    }

    /** 厳密な Y-m-d 検証。無効なら null。 */
    public static function validDate(?string $input): ?string
    {
        $input = trim((string) $input);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $input)) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $input));
        return checkdate($m, $d, $y) ? $input : null;
    }

    public static function jsonEncode($value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function jsonDecode(?string $json, $default = [])
    {
        if ($json === null || $json === '') {
            return $default;
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : $default;
    }

    /** IP がプライベート/ループバック/リンクローカル等でないか検査する（SSRF対策用） */
    public static function isPublicIp(string $ip): bool
    {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
    }

    public static function clientIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }
}
