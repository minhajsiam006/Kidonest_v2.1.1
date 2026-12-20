<?php
declare(strict_types=1);

namespace Kidonest\Http;

final class Router
{
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->routes[$path]['GET'] = $handler;
    }

    public function post(string $path, callable $handler): void
    {
        $this->routes[$path]['POST'] = $handler;
    }

    public function patch(string $path, callable $handler): void
    {
        $this->routes[$path]['PATCH'] = $handler;
    }

    public function delete(string $path, callable $handler): void
    {
        $this->routes[$path]['DELETE'] = $handler;
    }

    public function dispatch(string $method, string $path): void
    {
        $method = strtoupper($method);
        $path = rtrim($path, '/') ?: '/';

        if (!isset($this->routes[$path])) {
            JsonResponse::error('not_found', 'The requested endpoint was not found.', 404);
            return;
        }

        if (!isset($this->routes[$path][$method])) {
            $allowed = array_keys($this->routes[$path]);
            header('Allow: ' . implode(', ', $allowed));
            JsonResponse::error(
                'method_not_allowed',
                'The request method is not allowed for this endpoint.',
                405
            );
            return;
        }

        call_user_func($this->routes[$path][$method]);
    }
}
