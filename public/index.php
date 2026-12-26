<?php
declare(strict_types=1);

// Local testing with "php -S": serve existing files (CSS/JS) directly
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

// Typical Plesk case: open_basedir only allows the document root public/
if (!@is_file(dirname(__DIR__) . '/src/bootstrap.php')) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo "Catchalias cannot read its program files (" . dirname(__DIR__) . "/src).\n\n"
        . "Usually open_basedir is restricted to the public/ folder (currently: " . ini_get('open_basedir') . ").\n"
        . "Fix A: control panel -> domain -> PHP settings -> set open_basedir to {WEBSPACEROOT}{/}{:}{TMP}{/}.\n"
        . "Fix B: set the domain's document root to the project folder (without /public).\n"
        . "If the src/ folder is really missing, upload the whole project folder again.\n";
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

use Catchalias\App;
use Catchalias\Auth;
use Catchalias\Web\Api;
use Catchalias\Web\Controller;
use Catchalias\Web\Router;
use Catchalias\Web\View;

ini_set('display_errors', '0');

$path0 = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$isApi = str_contains($path0, '/api/v1') || str_contains($path0, '/api/auth/');

/**
 * Error page. Deliberately sent with HTTP 200 instead of 500: Plesk likes to
 * replace 500 responses with its own error page, hiding the actual cause.
 */
$fail = static function (string $title, string $text) use ($isApi): never {
    @file_put_contents(CATCHALIAS_ROOT . '/data/error.log', date('c') . " $title: $text\n", FILE_APPEND);
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Catchalias-Error: 1');
        if ($isApi) {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(['message' => $title]);
            exit;
        }
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo "Catchalias – $title\n\n$text\n\n" . t('Details are in data/error.log (see README, troubleshooting).') . "\n";
    exit;
};

try {
    $app = App::boot();
} catch (\Throwable $e) {
    $fail(t('Configuration missing or invalid'), $e->getMessage()
        . ($e instanceof \ParseError ? ' ' . t('(config/config.php, line {line})', ['line' => $e->getLine()]) : ''));
}

// Check the database early and show an understandable hint on errors
try {
    $app->db();
} catch (\PDOException $e) {
    @file_put_contents(CATCHALIAS_ROOT . '/data/error.log', date('c') . ' DB: ' . $e->getMessage() . "\n", FILE_APPEND);
    preg_match('/\[(\d{4})\]/', $e->getMessage(), $m);
    $code = $m[1] ?? (string)$e->getCode();
    $hint = match ($code) {
        '2002', '2003', '2005', '2006' => t('The database server is not reachable. Check the host in db.dsn: on many Plesk servers the database runs on a separate server – use the host or IP shown in the control panel under "Databases", not "localhost".'),
        '1045' => t('Database user name or password is wrong (db.user / db.password).'),
        '1044' => t('The database user has no access to this database. Assign the user to the database in the control panel.'),
        '1049' => t('This database does not exist. dbname must be the database name (often with a prefix, e.g. k123456_catchalias) – not the user name.'),
        '1142', '1227' => t('The database user is not allowed to create tables. It needs full privileges on the database.'),
        '1071' => t('The database server is too old (index too long). Please use MySQL 8 or MariaDB 10.3 or newer.'),
        '2054', '1251' => t('The PHP version is too old to log in to MySQL 8. Please select PHP 8.2 or newer.'),
        default => t('Unknown database error. The full message is in data/error.log.'),
    };
    $fail(t('No connection to the database (error code {code})', ['code' => $code]), $hint);
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri = $path0;
$base = $app->basePath();
if ($base !== '' && str_starts_with($uri, $base)) {
    $uri = substr($uri, strlen($base));
}
$path = '/' . trim(rawurldecode($uri), '/');
if ($path === '/index.php') {
    $path = '/';
}

try {
    if ($path === '/api/v1' || str_starts_with($path, '/api/v1/') || str_starts_with($path, '/api/auth/')) {
        (new Api($app))->handle($method, $path);
        exit;
    }
    $auth = new Auth($app->db(), $base);
    $auth->start();
    $view = new View($app, $auth);
    $router = new Router();
    (new Controller($app, $auth, $view))->routes($router);
    if (!$router->dispatch($method, $path)) {
        $view->user = $auth->user();
        $view->render('error', ['title' => t('Not found'), 'message' => t('This page does not exist.')], 404, $view->user !== null);
    }
} catch (\Throwable $e) {
    $detail = get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    // As long as no user exists yet (setup phase), show the details directly
    $setupPhase = false;
    try {
        $setupPhase = (int)$app->db()->value('SELECT COUNT(*) FROM users') === 0;
    } catch (\Throwable) {
        $setupPhase = true;
    }
    $fail(t('Internal error'), $setupPhase ? $detail : t('Details are in data/error.log.'));
}
