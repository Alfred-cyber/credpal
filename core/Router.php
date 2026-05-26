<?php
// ================================================================
// CREDPAL — Router
// ================================================================

class Router
{
    private static array $routes = [];

    public static function get(string $path, callable|array $handler): void
    {
        self::$routes['GET'][$path] = $handler;
    }

    public static function post(string $path, callable|array $handler): void
    {
        self::$routes['POST'][$path] = $handler;
    }

    public static function put(string $path, callable|array $handler): void
    {
        self::$routes['PUT'][$path] = $handler;
    }

    public static function patch(string $path, callable|array $handler): void
    {
        self::$routes['PATCH'][$path] = $handler;
    }

    public static function delete(string $path, callable|array $handler): void
    {
        self::$routes['DELETE'][$path] = $handler;
    }

    public static function dispatch(string $method, string $uri): void
    {
        // Strip query string
        $path = strtok($uri, '?');
        // Normalise trailing slash
        $path = rtrim($path, '/') ?: '/';

        $methodRoutes = self::$routes[$method] ?? [];

        foreach ($methodRoutes as $routePath => $handler) {
            $params = self::matchRoute($routePath, $path);
            if ($params !== null) {
                self::callHandler($handler, $params);
                return;
            }
        }

        Response::error("Route $method $path not found", 404);
    }

    /**
     * Match a route pattern like /orders/{id} against a real path.
     * Returns array of named captures, or null if no match.
     */
    private static function matchRoute(string $pattern, string $path): ?array
    {
        // Escape and replace {param} with named capture groups
        $regex = preg_replace('/\{([a-zA-Z_]+)\}/', '(?P<$1>[^/]+)', $pattern);
        $regex = '#^' . $regex . '$#';

        if (preg_match($regex, $path, $matches)) {
            // Filter out numeric keys
            return array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
        }

        return null;
    }

    private static function callHandler(callable|array $handler, array $params): void
    {
        if (is_array($handler)) {
            [$class, $method] = $handler;
            $instance = new $class();
            $instance->$method($params);
        } else {
            $handler($params);
        }
    }
}
