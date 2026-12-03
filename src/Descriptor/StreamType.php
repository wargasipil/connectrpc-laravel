<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Descriptor;

/**
 * The kind of an RPC method.
 */
enum StreamType: string
{
    case Unary = 'unary';
    case ClientStream = 'client_stream';
    case ServerStream = 'server_stream';
    case BidiStream = 'bidi_stream';
}
