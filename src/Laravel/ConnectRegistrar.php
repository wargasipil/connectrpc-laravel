<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Laravel;

use Illuminate\Routing\Router;
use Wargasipil\ConnectRpc\ConnectService;
use Wargasipil\ConnectRpc\Descriptor\DescribesService;

/**
 * What the `Connect` facade calls: registers the routes of service handlers.
 */
final class ConnectRegistrar
{
    public function __construct(private readonly Router $router)
    {
    }

    /**
     * Routes for a handler class: one per method of each generated
     * `<Service>Interface` the class implements. Pass $descriptor (a
     * generated `<Service>Descriptor` class) to serve only that service.
     *
     * @param class-string                        $handler
     * @param class-string<DescribesService>|null $descriptor
     */
    public function service(string $handler, ?string $descriptor = null): PendingServiceRegistration
    {
        if (! class_exists($handler)) {
            throw new \InvalidArgumentException("Connect handler class [{$handler}] does not exist.");
        }
        if ($descriptor !== null) {
            if (! is_subclass_of($descriptor, DescribesService::class)) {
                throw new \InvalidArgumentException("[{$descriptor}] is not a generated service descriptor.");
            }
            $descriptors = [$descriptor];
        } else {
            $descriptors = self::descriptorsFor($handler);
            if ($descriptors === []) {
                throw new \InvalidArgumentException(
                    "Connect handler [{$handler}] implements no generated service interface: "
                    .'implement a <Service>Interface made by protoc-gen-connect-laravel.',
                );
            }
        }

        return new PendingServiceRegistration($this->router, $handler, $descriptors);
    }

    /**
     * The descriptor classes of the generated service interfaces a class
     * implements.
     *
     * @param class-string $handler
     *
     * @return list<class-string<DescribesService>>
     */
    public static function descriptorsFor(string $handler): array
    {
        $descriptors = [];
        foreach (class_implements($handler) ?: [] as $interface) {
            if (! is_subclass_of($interface, ConnectService::class) || ! defined($interface.'::DESCRIPTOR')) {
                continue;
            }
            $descriptor = constant($interface.'::DESCRIPTOR');
            if (is_string($descriptor) && is_subclass_of($descriptor, DescribesService::class)) {
                $descriptors[] = $descriptor;
            }
        }
        sort($descriptors);

        return array_values(array_unique($descriptors));
    }
}
