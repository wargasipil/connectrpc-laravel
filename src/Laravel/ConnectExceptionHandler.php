<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Laravel;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Wargasipil\ConnectRpc\Server\Server;

/**
 * Wraps the app's exception handler while a Connect route runs, so an
 * exception thrown by route middleware (auth, throttle, can) is answered
 * as a Connect or gRPC-Web error instead of Laravel's HTML or JSON page.
 *
 * Reporting stays with the app's handler. Requests that are not on a
 * Connect route are passed through unchanged.
 *
 * @internal
 */
final class ConnectExceptionHandler implements ExceptionHandler
{
    public function __construct(
        private readonly ExceptionHandler $inner,
        private readonly Container $container,
    ) {
    }

    public function inner(): ExceptionHandler
    {
        return $this->inner;
    }

    public function report(\Throwable $e)
    {
        $this->inner->report($e);
    }

    public function shouldReport(\Throwable $e)
    {
        return $this->inner->shouldReport($e);
    }

    public function render($request, \Throwable $e)
    {
        $data = RouteData::fromRequest($request);
        if ($data !== null) {
            return $this->container->make(Server::class)->errorResponse($request, $data->method, $e);
        }

        return $this->inner->render($request, $e);
    }

    public function renderForConsole($output, \Throwable $e)
    {
        $this->inner->renderForConsole($output, $e);
    }

    /**
     * Methods of the app's handler that are not in the contract
     * (renderable(), reportable(), ...) keep working.
     *
     * @param array<int, mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->inner->{$name}(...$arguments);
    }
}
