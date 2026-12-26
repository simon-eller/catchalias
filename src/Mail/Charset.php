<?php
declare(strict_types=1);

namespace Catchalias\Mail;

final class Charset
{
    /** Robustly converts bytes in any charset to UTF-8. */
    public static function toUtf8(string $s, ?string $charset): string
    {
        $cs = strtolower(trim((string)$charset, " \t\"'"));
        if ($cs === '' || $cs === 'us-ascii' || $cs === 'ascii' || $cs === 'utf-8' || $cs === 'utf8') {
            if (mb_check_encoding($s, 'UTF-8')) {
                return $s;
            }
            return $cs === '' || str_contains($cs, 'ascii') ? self::convert($s, 'Windows-1252') : mb_scrub($s, 'UTF-8');
        }
        if (in_array($cs, ['iso-8859-1', 'iso8859-1', 'latin1', 'latin-1', 'l1', 'cp819'], true)) {
            $cs = 'Windows-1252'; // in practice mostly cp1252
        }
        return self::convert($s, $cs);
    }

    private static function convert(string $s, string $from): string
    {
        try {
            $r = @mb_convert_encoding($s, 'UTF-8', $from);
            if (is_string($r)) {
                return $r;
            }
        } catch (\ValueError) {
            // charset unknown to mbstring → try iconv
        }
        if (function_exists('iconv')) {
            $r = @iconv($from, 'UTF-8//IGNORE', $s);
            if (is_string($r) && $r !== '') {
                return $r;
            }
        }
        return mb_scrub($s, 'UTF-8');
    }
}
