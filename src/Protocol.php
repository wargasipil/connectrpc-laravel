<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc;

/**
 * The RPC protocol of a call.
 */
enum Protocol: string
{
    case Connect = 'connect';
    case GrpcWeb = 'grpc-web';
}
