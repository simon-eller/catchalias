<?php
declare(strict_types=1);

/*
 * Catchalias – email alias management for a catch-all mailbox on shared hosting.
 * Runs without Composer and without the PHP IMAP extension (PHP >= 8.1).
 */

define('CATCHALIAS_ROOT', dirname(__DIR__));
define('CATCHALIAS_VERSION', '1.1.0');

spl_autoload_register(static function (string $class): void {
    $prefix = 'Catchalias\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

/** HTML escaping for templates. */
function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Translate an English source string, e.g. t("Hello {name}", ['name' => $n]). */
function t(string $text, array $params = []): string
{
    return \Catchalias\I18n::translate($text, $params);
}
