<?php
declare(strict_types=1);

namespace Catchalias;

final class Util
{
    public static function now(): int
    {
        return time();
    }

    /** Cryptographically secure random string from an alphabet. */
    public static function randomString(int $length, string $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789'): string
    {
        $max = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }
        return $out;
    }

    public static function token(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function lower(string $s): string
    {
        return mb_strtolower(trim($s), 'UTF-8');
    }

    public static function truncate(string $s, int $max): string
    {
        if (mb_strlen($s, 'UTF-8') <= $max) {
            return $s;
        }
        return mb_substr($s, 0, $max - 1, 'UTF-8') . '…';
    }

    public static function clientIp(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public static function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $v = (float)$bytes;
        while ($v >= 1024 && $i < count($units) - 1) {
            $v /= 1024;
            $i++;
        }
        $de = I18n::locale() === 'de';
        return ($i === 0 ? (string)$bytes : number_format($v, 1, $de ? ',' : '.', $de ? '.' : ',')) . ' ' . $units[$i];
    }

    public static function formatTime(?int $ts, bool $withTime = true): string
    {
        if (!$ts) {
            return '–';
        }
        $de = I18n::locale() === 'de';
        return date($withTime ? ($de ? 'd.m.Y H:i' : 'Y-m-d H:i') : ($de ? 'd.m.Y' : 'Y-m-d'), $ts);
    }

    /** "5 min ago" etc. */
    public static function ago(?int $ts): string
    {
        if (!$ts) {
            return t('never');
        }
        $d = time() - $ts;
        if ($d < 60) {
            return t('just now');
        }
        if ($d < 3600) {
            return t('{n} min ago', ['n' => intdiv($d, 60)]);
        }
        if ($d < 86400) {
            return t('{n} h ago', ['n' => intdiv($d, 3600)]);
        }
        if ($d < 86400 * 30) {
            $days = intdiv($d, 86400);
            return $days === 1 ? t('1 day ago') : t('{n} days ago', ['n' => $days]);
        }
        return self::formatTime($ts, false);
    }
}
