<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Descriptor;

/**
 * Implemented by the generated `<Service>Descriptor` classes.
 */
interface DescribesService
{
    /**
     * The service's name and methods.
     */
    public static function service(): ServiceDescriptor;
}
