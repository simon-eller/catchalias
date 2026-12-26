<?php
declare(strict_types=1);

namespace Catchalias\Web;

final class Router
{
    /** @var list<array{0:string,1:string,2:callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->routes[] = ['GET', $pattern, $handler];
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->routes[] = ['POST', $pattern, $handler];
    }

    public function any(string $pattern, callable $handler): void
    {
        $this->routes[] = ['*', $pattern, $handler];
    }

    /** @return bool false if no route matches */
    public function dispatch(string $method, string $path): bool
    {
        foreach ($this->routes as [$m, $pattern, $handler]) {
            if ($m !== '*' && $m !== $method && !($m === 'GET' && $method === 'HEAD')) {
                continue;
            }
            $re = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
            if (preg_match($re, $path, $mm)) {
                $params = array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY);
                $handler(...array_values($params));
                return true;
            }
        }
        return false;
    }
}
