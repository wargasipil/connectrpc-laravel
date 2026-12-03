<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Laravel;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Wargasipil\ConnectRpc\Server\Server;
use Wargasipil\ConnectRpc\Server\ServerOptions;

/**
 * Registers the Connect server, the `Connect` facade, the config file, and
 * the Connect-format errors for route middleware. Laravel discovers it
 * automatically.
 */
final class ConnectServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/connect.php', 'connect');

        $this->app->singleton(Server::class, static function (Application $app): Server {
            /** @var \Illuminate\Contracts\Config\Repository $config */
            $config = $app->make('config');
            $settings = $config->get('connect', []);

            return new Server($app, ServerOptions::fromConfig(
                is_array($settings) ? $settings : [],
                (bool) $config->get('app.debug', false),
            ));
        });

        $this->app->singleton(ConnectRegistrar::class, static fn (Application $app): ConnectRegistrar => new ConnectRegistrar($app->make(Router::class)));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/connect.php' => $this->app->configPath('connect.php'),
            ], 'connect-config');
        }

        $events = $this->app->make(Dispatcher::class);
        $app = $this->app;

        // Exceptions from route middleware are rendered by Laravel's route
        // pipeline through the bound ExceptionHandler. While a Connect route
        // runs, that handler is wrapped so they come back as RPC errors.
        $events->listen(RouteMatched::class, static function (RouteMatched $event) use ($app): void {
            if (RouteData::fromRoute($event->route) === null) {
                return;
            }
            // Laravel's auth middleware redirects requests that do not want
            // JSON to a login page. RPC clients never want a redirect.
            // expectsJson() reads Symfony's parsed Accept list, which is cached
            // on first use: clear it before asking and after changing the header.
            $request = $event->request;
            self::forgetAcceptableContentTypes($request);
            if (! $request->expectsJson()) {
                $accept = (string) $request->headers->get('Accept', '');
                $request->headers->set('Accept', $accept === '' ? 'application/json' : 'application/json, '.$accept);
                self::forgetAcceptableContentTypes($request);
            }
            if (! $app->bound(ExceptionHandler::class)) {
                return;
            }
            $current = $app->make(ExceptionHandler::class);
            if ($current instanceof ConnectExceptionHandler) {
                return;
            }
            $app->instance(ExceptionHandler::class, new ConnectExceptionHandler($current, $app));
        });

        $events->listen(RequestHandled::class, static function () use ($app): void {
            if (! $app->resolved(ExceptionHandler::class)) {
                return;
            }
            $current = $app->make(ExceptionHandler::class);
            if ($current instanceof ConnectExceptionHandler) {
                $app->instance(ExceptionHandler::class, $current->inner());
            }
        });
    }

    /**
     * Drops Symfony's cached parse of the Accept header (a protected
     * property of Symfony\Component\HttpFoundation\Request).
     */
    private static function forgetAcceptableContentTypes(Request $request): void
    {
        (function (): void {
            $this->acceptableContentTypes = null;
        })->call($request);
    }
}
