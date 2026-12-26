<?php
declare(strict_types=1);

/*
 * Lists all translatable source strings and checks that every language file
 * covers them:  php tests/i18n_keys.php [--missing=de]
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

/** @return string[] */
function catchalias_i18n_keys(): array
{
    $root = dirname(__DIR__);
    $keys = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $path = $file->getPathname();
        if (!str_ends_with($path, '.php') || str_contains($path, '/lang/') || str_contains($path, '/tests/') || str_contains($path, '/config/')) {
            continue;
        }
        $code = (string)file_get_contents($path);
        // t('…') with single-quoted literal (escaped quotes allowed)
        if (preg_match_all("/\\bt\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $code, $m)) {
            foreach ($m[1] as $s) {
                $keys[] = str_replace(["\\'", '\\\\'], ["'", '\\'], $s);
            }
        }
    }
    // strings translated through variables
    foreach ([Catchalias\AliasGenerator::FORMATS, Catchalias\Store\Events::LABELS, Catchalias\Mail\Processor::FOLDERS] as $arr) {
        foreach ($arr as $s) {
            $keys[] = $s;
        }
    }
    $keys = array_values(array_unique($keys));
    sort($keys);
    return $keys;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $keys = catchalias_i18n_keys();
    $lang = null;
    foreach (array_slice($argv, 1) as $a) {
        if (preg_match('/^--missing=(\w+)$/', $a, $mm)) {
            $lang = $mm[1];
        }
    }
    if ($lang === null) {
        echo implode("\n", $keys), "\n", count($keys), " keys\n";
        exit(0);
    }
    $map = require dirname(__DIR__) . "/lang/$lang.php";
    $missing = array_diff($keys, array_keys($map));
    $unused = array_diff(array_keys($map), $keys);
    foreach ($missing as $k) {
        echo "MISSING: $k\n";
    }
    foreach ($unused as $k) {
        echo "UNUSED: $k\n";
    }
    echo count($keys) . ' keys, ' . count($missing) . ' missing, ' . count($unused) . " unused\n";
    exit($missing === [] ? 0 : 1);
}
