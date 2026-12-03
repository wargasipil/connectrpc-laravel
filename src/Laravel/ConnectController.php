<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Laravel;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Server\Server;

/**
 * The controller of every route made by `Connect::service()`. The route's
 * action tells it which method and handler class to run.
 */
final class ConnectController
{
    public function __construct(private readonly Server $server)
    {
    }

    public function __invoke(Request $request): Response
    {
        $data = RouteData::fromRequest($request);
        if ($data === null) {
            throw new ConnectException(Code::Internal, 'route has no Connect method: register it with Connect::service()');
        }

        return $this->server->handle($request, $data->method, $data->handler);
    }
}
