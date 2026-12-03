<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Descriptor;

/**
 * The method option `idempotency_level` from the .proto file.
 *
 * Unary methods marked NoSideEffects can also be called with HTTP GET.
 */
enum Idempotency: string
{
    case Unknown = 'idempotency_unknown';
    case NoSideEffects = 'no_side_effects';
    case Idempotent = 'idempotent';
}
