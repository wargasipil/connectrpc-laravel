<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Codec;

use Google\Protobuf\Internal\Message;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;

/**
 * The protobuf binary format.
 */
final class ProtoCodec implements Codec
{
    public function name(): string
    {
        return 'proto';
    }

    public function decode(string $data, string $class): Message
    {
        $message = new $class();
        try {
            $message->mergeFromString($data);
        } catch (\Throwable $e) {
            throw new ConnectException(Code::InvalidArgument, 'unmarshal into '.$class.': '.$e->getMessage(), previous: $e);
        }

        return $message;
    }

    public function encode(Message $message): string
    {
        return $message->serializeToString();
    }
}
