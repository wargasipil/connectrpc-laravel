<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Descriptor;

/**
 * A service: its fully-qualified name and its methods.
 */
final class ServiceDescriptor
{
    /** @var array<string, MethodDescriptor> */
    private array $methods = [];

    /**
     * @param string                 $name    Fully-qualified name, such as "greet.v1.GreetService".
     * @param list<MethodDescriptor> $methods
     */
    public function __construct(
        public readonly string $name,
        array $methods,
    ) {
        foreach ($methods as $method) {
            $this->methods[$method->name] = $method;
        }
    }

    /**
     * The method with this .proto name.
     *
     * @throws \InvalidArgumentException when the service has no such method
     */
    public function method(string $name): MethodDescriptor
    {
        return $this->methods[$name]
            ?? throw new \InvalidArgumentException(sprintf('service %s has no method %s', $this->name, $name));
    }

    /**
     * The method with this .proto name, or null.
     */
    public function findMethod(string $name): ?MethodDescriptor
    {
        return $this->methods[$name] ?? null;
    }

    /**
     * @return list<MethodDescriptor>
     */
    public function methods(): array
    {
        return array_values($this->methods);
    }
}
