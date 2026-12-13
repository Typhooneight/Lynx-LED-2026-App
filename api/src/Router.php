<?php
declare(strict_types=1);

namespace Lynx;

final class Router
{
    /** @var array<string, array<string, callable>> */
    private array $routes = [];

    /** @var list<array{method: string, regex: string, params: list<string>, handler: callable}> */
    private array $patterns = [];

    public function get(string $path, callable $handler): void
    {
        $this->map('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): void
    {
        $this->map('POST', $path, $handler);
    }

    public function put(string $path, callable $handler): void
    {
        $this->map('PUT', $path, $handler);
    }

    public function patch(string $path, callable $handler): void
    {
        $this->map('PATCH', $path, $handler);
    }

    public function delete(string $path, callable $handler): void
    {
        $this->map('DELETE', $path, $handler);
    }

    public function map(string $method, string $path, callable $handler): void
    {
        $method = strtoupper($method);
        $normalized = $this->normalize($path);

        if (str_contains($normalized, '{')) {
            $params = [];
            $regex = preg_replace_callback(
                '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
                static function (array $m) use (&$params): string {
                    $params[] = $m[1];
                    return '([^/]+)';
                },
                $normalized
            );
            $this->patterns[] = [
                'method' => $method,
                'regex' => '#^' . $regex . '$#',
                'params' => $params,
                'handler' => $handler,
            ];
            return;
        }

        $this->routes[$method][$normalized] = $handler;
    }

    public function dispatch(string $method, string $uri): void
    {
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $path = $this->normalize($path);

        // Strip public-path /api or bare /api depending on deploy path.
        // Keep /lynx_led/api for any dual-path / redirect edge cases during cutover.
        foreach (['/lynxdevices/api', '/lynx_led/api', '/api'] as $prefix) {
            if ($path === $prefix) {
                $path = '/';
                break;
            }
            if (str_starts_with($path, $prefix . '/')) {
                $path = substr($path, strlen($prefix));
                break;
            }
        }
        $path = $this->normalize($path);

        $method = strtoupper($method);
        Request::setRouteParams([]);

        $handler = $this->routes[$method][$path] ?? null;
        if ($handler !== null) {
            $handler();
            return;
        }

        foreach ($this->patterns as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }
            $params = [];
            foreach ($route['params'] as $i => $name) {
                $params[$name] = rawurldecode((string) ($matches[$i + 1] ?? ''));
            }
            Request::setRouteParams($params);
            ($route['handler'])();
            return;
        }

        Response::error('not_found', 'Route not found', 404);
    }

    private function normalize(string $path): string
    {
        $path = '/' . trim($path, '/');
        return $path === '/' ? '/' : rtrim($path, '/');
    }
}
