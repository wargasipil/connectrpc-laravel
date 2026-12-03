<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Feature;

use Fixture\V1\EchoServiceDescriptor;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Wargasipil\ConnectRpc\Laravel\ConnectController;
use Wargasipil\ConnectRpc\Laravel\ConnectRegistrar;
use Wargasipil\ConnectRpc\Laravel\Facades\Connect;
use Wargasipil\ConnectRpc\Tests\Fixtures\EchoHandler;
use Wargasipil\ConnectRpc\Tests\TestCase;

final class RoutingTest extends TestCase
{
    public function testOneRoutePerMethodWithGetForNoSideEffects(): void
    {
        $routes = $this->connectRoutes('api/');
        self::assertSame([
            'api/fixture.v1.EchoService/Chat' => ['POST'],
            'api/fixture.v1.EchoService/Collect' => ['POST'],
            'api/fixture.v1.EchoService/Count' => ['POST'],
            'api/fixture.v1.EchoService/Echo' => ['POST'],
            'api/fixture.v1.EchoService/Fail' => ['POST'],
            'api/fixture.v1.EchoService/Get' => ['GET', 'HEAD', 'POST'],
        ], array_map(static function (Route $r): array {
            $methods = $r->methods();
            sort($methods);

            return $methods;
        }, $routes));

        foreach ($routes as $route) {
            self::assertSame(ConnectController::class.'@__invoke', $route->getAction('uses'), 'a controller action, never a closure');
            self::assertContains('api', $route->gatherMiddleware(), 'the group middleware applies');
        }
    }

    public function testRouteMiddlewareAndNoCsrf(): void
    {
        $route = $this->connectRoutes('secure/')['secure/fixture.v1.EchoService/Echo'];
        self::assertContains(\Wargasipil\ConnectRpc\Tests\Fixtures\TestAuth::class, $route->gatherMiddleware());

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->middleware('web')->prefix('in-web')->group(static function (): void {
            Connect::service(EchoHandler::class);
        });
        $router->getRoutes()->refreshNameLookups();
        $web = $this->connectRoutes('in-web/')['in-web/fixture.v1.EchoService/Echo'];
        $resolved = $router->gatherRouteMiddleware($web);
        self::assertNotEmpty($resolved);
        foreach ($resolved as $middleware) {
            self::assertIsString($middleware);
            self::assertStringNotContainsString('Csrf', $middleware);
            self::assertStringNotContainsString('RequestForgery', $middleware);
        }
    }

    public function testNamesAndExplicitDescriptor(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->prefix('named')->group(static function (): void {
            Connect::service(EchoHandler::class, EchoServiceDescriptor::class)->name('echo.');
        });
        $router->getRoutes()->refreshNameLookups();
        self::assertSame('named/fixture.v1.EchoService/Echo', $router->getRoutes()->getByName('echo.Echo')?->uri());

        self::assertSame([EchoServiceDescriptor::class], ConnectRegistrar::descriptorsFor(EchoHandler::class));
    }

    public function testHandlerWithoutAServiceInterfaceIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('implements no generated service interface');
        Connect::service(\stdClass::class);
    }

    public function testRouteList(): void
    {
        Artisan::call('route:list', ['--json' => true, '--path' => 'fixture.v1']);
        $routes = json_decode(Artisan::output(), true);
        self::assertIsArray($routes);
        $uris = array_column($routes, 'uri');
        self::assertContains('api/fixture.v1.EchoService/Echo', $uris);
        self::assertContains('secure/fixture.v1.EchoService/Count', $uris);
        foreach ($routes as $route) {
            self::assertStringContainsString('ConnectController', (string) $route['action']);
        }
    }

    public function testCachedRoutesServeCalls(): void
    {
        // What `php artisan route:cache` writes: the compiled routes, as PHP code.
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        // As RouteCacheCommand does: closure routes (testbench adds some) are
        // serialized first, so var_export can write every route.
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $route->prepareForSerialization();
        }
        $file = tempnam(sys_get_temp_dir(), 'routes').'.php';
        file_put_contents($file, '<?php return '.var_export($router->getRoutes()->compile(), true).';');
        $compiled = require $file;
        unlink($file);

        $router->setCompiledRoutes($compiled);
        self::assertInstanceOf(CompiledRouteCollection::class, $router->getRoutes());

        $this->rpc('/api/fixture.v1.EchoService/Echo', '{"text":"cached"}', ['Content-Type' => 'application/json'])
            ->assertOk()->assertJson(['text' => 'cached']);
        $this->get('/api/fixture.v1.EchoService/Get?encoding=json&message=%7B%22text%22%3A%22g%22%7D')
            ->assertOk()->assertJson(['text' => 'g', 'httpMethod' => 'GET']);
        $this->rpc('/secure/fixture.v1.EchoService/Echo', '{}', ['Content-Type' => 'application/json'])
            ->assertStatus(401)->assertJson(['code' => 'unauthenticated']);
    }

    /**
     * @return array<string, Route> uri to route, for Connect routes under a prefix
     */
    private function connectRoutes(string $prefix): array
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $routes = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), $prefix) && is_array($route->getAction('connect'))) {
                $routes[$route->uri()] = $route;
            }
        }
        ksort($routes);

        return $routes;
    }
}
