<?php
declare(strict_types=1);

namespace Catchalias\Mail;

/** Helpers for email headers (RFC 2047/2231/5322). */
final class Header
{
    /** Decodes "=?charset?B|Q?...?=" to UTF-8. */
    public static function decode(string $value): string
    {
        $value = preg_replace('/\r\n(?=[ \t])/', '', $value) ?? $value;
        if (!mb_check_encoding($value, 'UTF-8')) {
            $value = Charset::toUtf8($value, 'Windows-1252'); // raw 8-bit outside of encoded words
        }
        $word = '=\?[^?\s]+\?[bBqQ]\?[^?\s]*\?=';
        // whitespace between two encoded words is not part of the text
        $value = preg_replace('/(' . $word . ')\s+(?=' . $word . ')/', '$1', $value) ?? $value;
        $out = preg_replace_callback('/=\?([^?\s]+)\?([bBqQ])\?([^?\s]*)\?=/', static function (array $m): string {
            $charset = $m[1];
            if (($p = strpos($charset, '*')) !== false) {
                $charset = substr($charset, 0, $p);
            }
            if (strtoupper($m[2]) === 'B') {
                $bytes = base64_decode($m[3], false);
                if ($bytes === false) {
                    return $m[0];
                }
            } else {
                $bytes = quoted_printable_decode(str_replace('_', ' ', $m[3]));
            }
            return Charset::toUtf8($bytes, $charset);
        }, $value);
        return $out ?? $value;
    }

    public static function needsEncoding(string $s): bool
    {
        return preg_match('/[^\x20-\x7E\t]/', $s) === 1;
    }

    /** Unstructured header (e.g. Subject) → ASCII-safe. */
    public static function encodeText(string $text): string
    {
        $text = str_replace(["\r", "\n"], ' ', $text);
        if (!self::needsEncoding($text)) {
            return $text;
        }
        return implode(' ', self::encodeWords($text));
    }

    /** @return string[] encoded words with at most 45 bytes payload (≤ 72 chars) */
    public static function encodeWords(string $text): array
    {
        $text = mb_scrub($text, 'UTF-8');
        $words = [];
        $chunk = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $ch) {
            if ($chunk !== '' && strlen($chunk) + strlen($ch) > 45) {
                $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
                $chunk = '';
            }
            $chunk .= $ch;
        }
        if ($chunk !== '') {
            $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
        }
        return $words;
    }

    /** "Name <a@b>" with correct encoding/quoting. */
    public static function formatAddress(?string $name, string $email): string
    {
        $name = trim(preg_replace('/[\r\n\t]+/', ' ', (string)$name) ?? '');
        $email = trim(str_replace(["\r", "\n", '<', '>'], '', $email));
        if ($name === '') {
            return $email;
        }
        if (self::needsEncoding($name)) {
            return self::encodeText($name) . ' <' . $email . '>';
        }
        if (preg_match('/[()<>\[\]:;@\\\\,."]/', $name)) {
            $name = '"' . addcslashes($name, '"\\') . '"';
        }
        return $name . ' <' . $email . '>';
    }

    /** Builds a (folded) header line without trailing CRLF. */
    public static function fold(string $name, string $value): string
    {
        $value = preg_replace('/[\r\n]+/', ' ', $value) ?? '';
        $tokens = explode(' ', $value);
        $lines = [];
        $current = $name . ':';
        foreach ($tokens as $i => $tok) {
            if ($i > 0 && strlen($current) + 1 + strlen($tok) > 78 && trim($current) !== $name . ':') {
                $lines[] = $current;
                $current = ' ' . $tok;
            } else {
                $current .= ' ' . $tok;
            }
        }
        $lines[] = $current;
        return implode("\r\n", $lines);
    }

    /**
     * Splits "type/sub; a=b; c=\"d\"" including RFC 2231 parameters.
     * @return array{0:string,1:array<string,string>}
     */
    public static function parseParams(string $value): array
    {
        $parts = self::splitOutsideQuotes($value, ';');
        $main = strtolower(trim((string)array_shift($parts)));
        $params = [];
        $continued = [];
        foreach ($parts as $p) {
            $eq = strpos($p, '=');
            if ($eq === false) {
                continue;
            }
            $k = strtolower(trim(substr($p, 0, $eq)));
            $v = trim(substr($p, $eq + 1));
            if (strlen($v) >= 2 && $v[0] === '"' && str_ends_with($v, '"')) {
                $v = preg_replace('/\\\\(.)/s', '$1', substr($v, 1, -1)) ?? '';
            }
            if (preg_match('/^(.+?)\*(\d+)(\*?)$/', $k, $m)) {
                $continued[$m[1]][(int)$m[2]] = [$v, $m[3] === '*'];
                continue;
            }
            if (str_ends_with($k, '*')) {
                $params[substr($k, 0, -1)] = self::decode2231($v);
                continue;
            }
            $params[$k] = $v;
        }
        foreach ($continued as $k => $pieces) {
            ksort($pieces);
            $charset = null;
            $s = '';
            foreach ($pieces as $i => [$v, $encoded]) {
                if ($encoded) {
                    if ($i === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $v, $m)) {
                        $charset = $m[1];
                        $v = $m[2];
                    }
                    $s .= rawurldecode($v);
                } else {
                    $s .= $v;
                }
            }
            $params[$k] = $charset ? Charset::toUtf8($s, $charset) : $s;
        }
        return [$main, $params];
    }

    private static function decode2231(string $v): string
    {
        if (preg_match("/^([^']*)'[^']*'(.*)$/s", $v, $m)) {
            return Charset::toUtf8(rawurldecode($m[2]), $m[1] ?: 'utf-8');
        }
        return rawurldecode($v);
    }

    /** @return string[] */
    public static function splitOutsideQuotes(string $s, string $sep): array
    {
        $out = [];
        $cur = '';
        $inQuote = false;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($inQuote && $c === '\\' && $i + 1 < $len) {
                $cur .= $c . $s[++$i];
                continue;
            }
            if ($c === '"') {
                $inQuote = !$inQuote;
            } elseif ($c === $sep && !$inQuote) {
                $out[] = $cur;
                $cur = '';
                continue;
            }
            $cur .= $c;
        }
        $out[] = $cur;
        return $out;
    }
}
