<?php
/**
 * shared/router.php
 * -----------------
 * A tiny URL router. Each feature's router.php registers its pages:
 *
 *     $router->get('/seller/apply', function (): void { ... });
 *     $router->post('/admin/sellers/{seller_id}/approve', function (array $params): void { ... });
 *
 * {name} in a pattern matches digits only and is passed in $params.
 */

declare(strict_types=1);

final class Router
{
    /** @var array<int, array{method: string, regex: string, handler: callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    private function add(string $method, string $pattern, callable $handler): void
    {
        // '/admin/sellers/{seller_id}/approve' -> '#^/admin/sellers/(?P<seller_id>\d+)/approve$#'
        $regex = preg_replace('#\{([a-z_]+)\}#', '(?P<$1>\d+)', $pattern);
        $this->routes[] = ['method' => $method, 'regex' => "#^{$regex}$#", 'handler' => $handler];
    }

    public function dispatch(string $method, string $path): void
    {
        if ($method === 'HEAD') {
            $method = 'GET';
        }
        $allowed = [];
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $match)) {
                continue;
            }
            if ($route['method'] !== $method) {
                $allowed[] = $route['method'];
                continue;
            }
            $params = array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY);
            ($route['handler'])(array_map('intval', $params));
            return;
        }
        throw new HttpError($allowed ? 405 : 404, array_unique($allowed));
    }
}
