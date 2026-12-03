<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Laravel;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Wargasipil\ConnectRpc\Descriptor\DescribesService;
use Wargasipil\ConnectRpc\Descriptor\MethodDescriptor;

/**
 * The RPC a Connect route serves, kept in the route's action array under
 * "connect" (plain strings, so `php artisan route:cache` can store it).
 *
 * @internal
 */
final class RouteData
{
    public const ACTION_KEY = 'connect';

    /**
     * @param class-string $handler
     */
    public function __construct(
        public readonly MethodDescriptor $method,
        public readonly string $handler,
    ) {
    }

    /**
     * @param class-string<DescribesService> $descriptor
     * @param class-string                   $handler
     *
     * @return array{descriptor: class-string<DescribesService>, method: string, handler: class-string}
     */
    public static function action(string $descriptor, string $method, string $handler): array
    {
        return ['descriptor' => $descriptor, 'method' => $method, 'handler' => $handler];
    }

    /**
     * The RPC of the request's matched route, or null when it is not a
     * Connect route.
     */
    public static function fromRequest(Request $request): ?self
    {
        // Through the resolver: Request::route()'s declared return type
        // differs between Laravel versions.
        $route = ($request->getRouteResolver())();

        return $route instanceof Route ? self::fromRoute($route) : null;
    }

    public static function fromRoute(Route $route): ?self
    {
        $data = $route->getAction(self::ACTION_KEY);
        if (! is_array($data)) {
            return null;
        }
        $descriptor = $data['descriptor'] ?? null;
        $name = $data['method'] ?? null;
        $handler = $data['handler'] ?? null;
        if (! is_string($descriptor) || ! is_string($name) || ! is_string($handler)
            || ! is_subclass_of($descriptor, DescribesService::class)) {
            return null;
        }
        $method = $descriptor::service()->findMethod($name);
        if ($method === null || ! class_exists($handler)) {
            return null;
        }

        return new self($method, $handler);
    }
}
