<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Descriptor;

use Google\Protobuf\Internal\Message;

/**
 * One RPC method: its names, message classes and kind.
 *
 * Generated code creates these; routing and the client read them, so no
 * reflection is needed at run time.
 */
final class MethodDescriptor
{
    /**
     * @param string                $service     Fully-qualified service name, such as "greet.v1.GreetService".
     * @param string                $name        Method name as in the .proto file, such as "Greet".
     * @param string                $phpMethod   Method name in the generated interface and client, such as "greet".
     * @param class-string<Message> $inputClass  Request message class.
     * @param class-string<Message> $outputClass Response message class.
     */
    public function __construct(
        public readonly string $service,
        public readonly string $name,
        public readonly string $phpMethod,
        public readonly string $inputClass,
        public readonly string $outputClass,
        public readonly StreamType $streamType = StreamType::Unary,
        public readonly Idempotency $idempotency = Idempotency::Unknown,
    ) {
    }

    /**
     * The URL path of the method, such as "/greet.v1.GreetService/Greet".
     */
    public function path(): string
    {
        return '/'.$this->service.'/'.$this->name;
    }

    /**
     * Whether the Connect protocol may call this method with HTTP GET.
     */
    public function allowsGet(): bool
    {
        return $this->streamType === StreamType::Unary && $this->idempotency === Idempotency::NoSideEffects;
    }

    /**
     * Whether this package can serve and call the method: unary and server
     * streaming. Client and bidirectional streams answer unimplemented.
     */
    public function isSupported(): bool
    {
        return $this->streamType === StreamType::Unary || $this->streamType === StreamType::ServerStream;
    }
}
