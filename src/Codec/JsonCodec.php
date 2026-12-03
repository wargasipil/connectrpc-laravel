<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Codec;

use Google\Protobuf\Internal\Message;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;

/**
 * The protobuf JSON format (protojson), through google/protobuf's
 * serializeToJsonString() and mergeFromJsonString(). Unknown fields in
 * incoming JSON are ignored, as Connect does, so both ends can add fields.
 */
final class JsonCodec implements Codec
{
    public function name(): string
    {
        return 'json';
    }

    public function decode(string $data, string $class): Message
    {
        if ($data === '') {
            throw new ConnectException(Code::InvalidArgument, 'unmarshal into '.$class.': zero-length payload is not a valid JSON object');
        }
        $message = new $class();
        try {
            $message->mergeFromJsonString($data, true);
        } catch (\Throwable $e) {
            throw new ConnectException(Code::InvalidArgument, 'unmarshal into '.$class.': '.$e->getMessage(), previous: $e);
        }

        return $message;
    }

    public function encode(Message $message): string
    {
        return $message->serializeToJsonString();
    }
}
