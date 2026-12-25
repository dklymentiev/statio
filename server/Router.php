<?php

declare(strict_types=1);

namespace Statio\Server;

/**
 * Minimal router with one-level path params ({foo}). Sufficient for Statio's
 * routes. If the route table outgrows this, swap for FastRoute.
 */
final class Router
{
    /** @var array<int,array{method:string,pattern:string,handler:callable,params:string[]}> */
    private array $routes = [];

    public function get(string $path, callable $handler): void    { $this->add('GET',  $path, $handler); }
    public function post(string $path, callable $handler): void   { $this->add('POST', $path, $handler); }

    private function add(string $method, string $path, callable $handler): void
    {
        // Extract {name} placeholders, turn into regex.
        $params = [];
        $pattern = preg_replace_callback('#\{([a-zA-Z_]\w*)\}#', function ($m) use (&$params) {
            $params[] = $m[1];
            return '([^/]+)';
        }, $path);

        $this->routes[] = [
            'method'  => $method,
            'pattern' => '#^' . $pattern . '$#',
            'handler' => $handler,
            'params'  => $params,
        ];
    }

    public function dispatch(string $method, string $path): bool
    {
        foreach ($this->routes as $r) {
            if ($r['method'] !== $method) continue;
            if (preg_match($r['pattern'], $path, $m)) {
                $args = [];
                for ($i = 0; $i < count($r['params']); $i++) {
                    $args[] = $m[$i + 1];
                }
                ($r['handler'])(...$args);
                return true;
            }
        }
        return false;
    }
}
