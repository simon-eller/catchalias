<?php
declare(strict_types=1);

namespace Catchalias\Web;

use Catchalias\App;
use Catchalias\Auth;

/** Renders PHP templates inside the layout and provides URL helpers. */
final class View
{
    public ?array $user = null;
    public string $active = '';

    public function __construct(private App $app, private Auth $auth)
    {
    }

    public function url(string $path = '/', array $query = []): string
    {
        $q = array_filter($query, static fn($v): bool => $v !== null && $v !== '' && $v !== 0 && $v !== '0');
        return $this->app->basePath() . '/' . ltrim($path, '/') . ($q ? '?' . http_build_query($q) : '');
    }

    public function asset(string $file): string
    {
        $path = CATCHALIAS_ROOT . '/public/assets/' . $file;
        return $this->url('assets/' . $file, ['v' => is_file($path) ? (string)filemtime($path) : '1']);
    }

    public function csrf(): string
    {
        return $this->auth->csrf();
    }

    public function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . e($this->csrf()) . '">';
    }

    public function app(): App
    {
        return $this->app;
    }

    public static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        header('Cache-Control: no-store');
    }

    public function render(string $template, array $data = [], int $status = 200, bool $layout = true): void
    {
        http_response_code($status);
        self::securityHeaders();
        header('Content-Type: text/html; charset=utf-8');
        $v = $this;
        $flash = $this->auth->takeFlash();
        extract($data, EXTR_SKIP);
        ob_start();
        require CATCHALIAS_ROOT . '/templates/' . $template . '.php';
        $content = (string)ob_get_clean();
        require CATCHALIAS_ROOT . '/templates/' . ($layout ? 'layout.php' : 'layout_bare.php');
    }

    public function redirect(string $path, array $query = []): never
    {
        header('Location: ' . $this->url($path, $query), true, 303);
        exit;
    }

    /** Pagination. */
    public function pager(int $total, int $page, int $perPage, string $path, array $query): string
    {
        $pages = (int)ceil($total / max(1, $perPage));
        if ($pages <= 1) {
            return '';
        }
        $out = '<nav class="pager">';
        if ($page > 1) {
            $out .= '<a href="' . e($this->url($path, ['page' => $page - 1] + $query)) . '">← ' . e(t('Previous')) . '</a>';
        }
        $out .= '<span>' . e(t('Page {page} of {pages}', ['page' => $page, 'pages' => $pages])) . '</span>';
        if ($page < $pages) {
            $out .= '<a href="' . e($this->url($path, ['page' => $page + 1] + $query)) . '">' . e(t('Next')) . ' →</a>';
        }
        return $out . '</nav>';
    }

    public static function statusBadge(string $status): string
    {
        $map = ['active' => [t('Active'), 'ok'], 'inactive' => [t('Inactive'), 'warn'], 'deleted' => [t('Deleted'), 'bad']];
        [$label, $cls] = $map[$status] ?? [$status, ''];
        return '<span class="badge ' . $cls . '">' . e($label) . '</span>';
    }

    public static function labelChip(array $l): string
    {
        return '<span class="chip" style="--c:' . e($l['color']) . '">' . e($l['name']) . '</span>';
    }
}
