<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Client;

use Google\Protobuf\Internal\Message;

/**
 * The result of a unary call: the response message, headers and trailers.
 *
 * @template T of Message
 */
final class UnaryResponse
{
    /**
     * @param T                           $message
     * @param array<string, list<string>> $headers  lowercase names
     * @param array<string, list<string>> $trailers lowercase names
     */
    public function __construct(
        private readonly Message $message,
        private readonly array $headers,
        private readonly array $trailers,
    ) {
    }

    /**
     * @return T
     */
    public function message(): Message
    {
        return $this->message;
    }

    /**
     * @return array<string, list<string>>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * @return array<string, list<string>>
     */
    public function trailers(): array
    {
        return $this->trailers;
    }
}
