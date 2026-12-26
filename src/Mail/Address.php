<?php
declare(strict_types=1);

namespace Catchalias\Mail;

/** Parser for address lists ("Name" <a@b>, c@d (comment), group: x@y;). */
final class Address
{
    /** @return list<array{name:string,email:string}> */
    public static function parseList(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }
        $raw = preg_replace('/\r\n(?=[ \t])/', '', $raw) ?? $raw;
        $segments = [];
        $cur = '';
        $inQuote = false;
        $depth = 0;
        $inAngle = false;
        $len = strlen($raw);
        for ($i = 0; $i < $len; $i++) {
            $c = $raw[$i];
            if ($inQuote) {
                if ($c === '\\' && $i + 1 < $len) {
                    $cur .= $c . $raw[++$i];
                    continue;
                }
                if ($c === '"') {
                    $inQuote = false;
                }
                $cur .= $c;
                continue;
            }
            if ($depth > 0) {
                if ($c === '(') {
                    $depth++;
                } elseif ($c === ')') {
                    $depth--;
                } elseif ($c === '\\' && $i + 1 < $len) {
                    $cur .= $c . $raw[++$i];
                    continue;
                }
                $cur .= $c;
                continue;
            }
            if ($c === '"') {
                $inQuote = true;
            } elseif ($c === '(') {
                $depth = 1;
            } elseif ($c === '<') {
                $inAngle = true;
            } elseif ($c === '>') {
                $inAngle = false;
            } elseif (!$inAngle && ($c === ',' || $c === ';')) {
                $segments[] = $cur;
                $cur = '';
                continue;
            } elseif (!$inAngle && $c === ':') {
                $cur = ''; // drop group name
                continue;
            }
            $cur .= $c;
        }
        $segments[] = $cur;

        $out = [];
        foreach ($segments as $seg) {
            $parsed = self::parseOne($seg);
            if ($parsed !== null) {
                $out[] = $parsed;
            }
        }
        return $out;
    }

    /** @return array{name:string,email:string}|null */
    private static function parseOne(string $seg): ?array
    {
        $seg = trim($seg);
        if ($seg === '') {
            return null;
        }
        if (preg_match('/^(.*)<([^<>]*)>\s*(?:\(.*\))?\s*$/s', $seg, $m)) {
            $email = trim($m[2]);
            $email = preg_replace('/^@[^:]+:/', '', $email) ?? $email; // source route
            $name = self::cleanName($m[1]);
        } else {
            $comment = '';
            if (preg_match('/\((.*)\)/s', $seg, $cm)) {
                $comment = $cm[1];
            }
            $email = trim(preg_replace('/\(.*\)/s', '', $seg) ?? $seg);
            $name = self::cleanName($comment);
        }
        $email = trim($email, " \t\"'");
        if (!str_contains($email, '@')) {
            return null;
        }
        return ['name' => $name, 'email' => self::normalize($email)];
    }

    private static function cleanName(string $name): string
    {
        $name = trim($name);
        $name = preg_replace('/\((?:[^()\\\\]|\\\\.)*\)/', '', $name) ?? $name; // comments
        $name = trim($name);
        if (strlen($name) >= 2 && $name[0] === '"' && str_ends_with($name, '"')) {
            $name = preg_replace('/\\\\(.)/s', '$1', substr($name, 1, -1)) ?? $name;
        }
        return trim(Header::decode($name));
    }

    /** @return array{name:string,email:string}|null */
    public static function first(?string $raw): ?array
    {
        return self::parseList($raw)[0] ?? null;
    }

    public static function normalize(string $email): string
    {
        return strtolower(trim($email, " \t\r\n<>"));
    }

    public static function domain(string $email): string
    {
        $p = strrpos($email, '@');
        return $p === false ? '' : strtolower(substr($email, $p + 1));
    }

    public static function local(string $email): string
    {
        $p = strrpos($email, '@');
        return $p === false ? $email : substr($email, 0, $p);
    }

    public static function isValid(string $email): bool
    {
        return (bool)preg_match('/^[^\s@<>()\[\],;:"]{1,64}@[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/i', $email)
            && strlen($email) <= 254;
    }
}
