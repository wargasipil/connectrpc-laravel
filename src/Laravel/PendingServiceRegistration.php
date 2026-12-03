<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Laravel;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Wargasipil\ConnectRpc\Descriptor\DescribesService;

/**
 * The routes of one service handler, created when the registration is
 * destroyed (at the end of the statement), like `Route::resource()`.
 *
 *     Connect::service(GreetHandler::class)->middleware('auth:sanctum');
 *
 * gives `POST <prefix>/greet.v1.GreetService/<Method>` for every method,
 * plus `GET` for methods marked `idempotency_level = NO_SIDE_EFFECTS`.
 */
final class PendingServiceRegistration
{
    /** CSRF checks never apply to RPC routes: RPC clients send no CSRF token. */
    private const CSRF_MIDDLEWARE = [
        'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
        'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
        'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
    ];

    /** @var list<string> */
    private array $middleware = [];

    /** @var list<string> */
    private array $withoutMiddleware = [];

    private ?string $namePrefix = null;

    private bool $registered = false;

    /**
     * @param class-string                         $handler
     * @param non-empty-list<class-string<DescribesService>> $descriptors
     */
    public function __construct(
        private readonly Router $router,
        private readonly string $handler,
        private readonly array $descriptors,
    ) {
    }

    /**
     * Middleware for every route of the service.
     *
     * @param string|list<string> $middleware
     */
    public function middleware(string|array ...$middleware): self
    {
        foreach ($middleware as $item) {
            foreach ((array) $item as $name) {
                $this->middleware[] = $name;
            }
        }

        return $this;
    }

    /**
     * Middleware to leave out (from a group the routes are in).
     *
     * @param string|list<string> $middleware
     */
    public function withoutMiddleware(string|array $middleware): self
    {
        foreach ((array) $middleware as $name) {
            $this->withoutMiddleware[] = $name;
        }

        return $this;
    }

    /**
     * Names the routes "<prefix><Method>", for example `->name('greet.')`
     * gives "greet.Greet".
     */
    public function name(string $prefix): self
    {
        $this->namePrefix = $prefix;

        return $this;
    }

    /**
     * Creates the routes now (otherwise they are created when this object
     * goes away).
     *
     * @return list<Route>
     */
    public function register(): array
    {
        $this->registered = true;
        $action = $this->controllerAction();
        $routes = [];
        foreach ($this->descriptors as $descriptor) {
            $service = $descriptor::service();
            foreach ($service->methods() as $method) {
                $route = $this->router->match(
                    $method->allowsGet() ? ['GET', 'POST'] : ['POST'],
                    $service->name.'/'.$method->name,
                    [
                        'uses' => $action,
                        RouteData::ACTION_KEY => RouteData::action($descriptor, $method->name, $this->handler),
                    ],
                );
                if ($this->middleware !== []) {
                    $route->middleware($this->middleware);
                }
                $route->withoutMiddleware(array_merge(self::CSRF_MIDDLEWARE, $this->withoutMiddleware));
                if ($this->namePrefix !== null) {
                    $route->name($this->namePrefix.$method->name);
                }
                $routes[] = $route;
            }
        }

        return $routes;
    }

    public function __destruct()
    {
        if (! $this->registered) {
            $this->register();
        }
    }

    /**
     * "Controller@__invoke", with a leading backslash when a route group
     * sets a controller namespace, so the group does not prefix it.
     */
    private function controllerAction(): string
    {
        $action = ConnectController::class.'@__invoke';
        $groups = $this->router->getGroupStack();
        $group = end($groups);

        return is_array($group) && ! empty($group['namespace']) ? '\\'.$action : $action;
    }
}
