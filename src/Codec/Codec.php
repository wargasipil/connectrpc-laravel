<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Codec;

use Google\Protobuf\Internal\Message;
use Wargasipil\ConnectRpc\ConnectException;

/**
 * Turns messages into bytes and back.
 */
interface Codec
{
    /**
     * The codec's name on the wire: "proto" or "json".
     */
    public function name(): string;

    /**
     * @template T of Message
     *
     * @param class-string<T> $class
     *
     * @return T
     *
     * @throws ConnectException invalid_argument when the bytes do not decode
     */
    public function decode(string $data, string $class): Message;

    public function encode(Message $message): string;
}
