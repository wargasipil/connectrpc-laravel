<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Wargasipil\ConnectRpc\Laravel\ConnectRegistrar;
use Wargasipil\ConnectRpc\Laravel\PendingServiceRegistration;

/**
 * Registers Connect services in a routes file:
 *
 *     Connect::service(GreetHandler::class)->middleware('auth:sanctum');
 *
 * @method static PendingServiceRegistration service(string $handler, ?string $descriptor = null)
 *
 * @see ConnectRegistrar
 */
final class Connect extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ConnectRegistrar::class;
    }
}
