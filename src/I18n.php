<?php
declare(strict_types=1);

namespace Catchalias;

/**
 * Minimal translation layer. Source strings are English; other languages
 * live in lang/<code>.php as an array "English source" => "translation".
 */
final class I18n
{
    public const LANGUAGES = ['en' => 'English', 'de' => 'Deutsch'];

    private static string $locale = 'en';
    /** @var array<string,string> */
    private static array $map = [];

    public static function setLocale(string $locale): void
    {
        $locale = strtolower(substr(trim($locale), 0, 2));
        if (!isset(self::LANGUAGES[$locale])) {
            $locale = 'en';
        }
        self::$locale = $locale;
        self::$map = [];
        if ($locale !== 'en') {
            $file = CATCHALIAS_ROOT . '/lang/' . $locale . '.php';
            if (is_file($file)) {
                $map = require $file;
                self::$map = is_array($map) ? $map : [];
            }
        }
    }

    public static function locale(): string
    {
        return self::$locale;
    }

    /** @param array<string,string|int|float> $params replaces {key} */
    public static function translate(string $text, array $params = []): string
    {
        $text = self::$map[$text] ?? $text;
        if ($params !== []) {
            $replace = [];
            foreach ($params as $k => $v) {
                $replace['{' . $k . '}'] = (string)$v;
            }
            $text = strtr($text, $replace);
        }
        return $text;
    }

    /** @return array<string,string> */
    public static function map(): array
    {
        return self::$map;
    }
}
