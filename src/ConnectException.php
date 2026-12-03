<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc;

use Google\Protobuf\Internal\Message;

/**
 * An RPC error with a Code, a message, optional error details and metadata.
 *
 * Throw it from a handler to answer with that error. The typed client throws
 * it for every failed call, including network failures (unavailable) and
 * timeouts (deadline_exceeded).
 */
class ConnectException extends \RuntimeException
{
    /** @var list<ErrorDetail> */
    private array $errorDetails = [];

    /** @var array<string, list<string>> */
    private array $errorMetadata = [];

    /**
     * @param list<ErrorDetail|Message>          $details  Messages to send along, such as google.rpc.ErrorInfo.
     * @param array<string, string|list<string>> $metadata Headers (unary Connect) or trailers (streams, gRPC-Web) sent with the error.
     */
    public function __construct(
        private readonly Code $connectCode,
        string $message = '',
        array $details = [],
        array $metadata = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $connectCode->grpcCode(), $previous);
        foreach ($details as $detail) {
            $this->errorDetails[] = $detail instanceof ErrorDetail ? $detail : ErrorDetail::fromMessage($detail);
        }
        foreach ($metadata as $name => $values) {
            $this->errorMetadata[strtolower((string) $name)] = (array) $values;
        }
    }

    /**
     * The error's Code.
     */
    public function code(): Code
    {
        return $this->connectCode;
    }

    /**
     * The message without the code, as sent on the wire.
     */
    public function rawMessage(): string
    {
        return $this->getMessage();
    }

    /**
     * @return list<ErrorDetail>
     */
    public function details(): array
    {
        return $this->errorDetails;
    }

    /**
     * Metadata sent with the error, lowercase names to their values.
     *
     * @return array<string, list<string>>
     */
    public function metadata(): array
    {
        return $this->errorMetadata;
    }

    /**
     * Adds an error detail.
     */
    public function withDetail(ErrorDetail|Message $detail): static
    {
        $this->errorDetails[] = $detail instanceof ErrorDetail ? $detail : ErrorDetail::fromMessage($detail);

        return $this;
    }

    /**
     * Adds a metadata value.
     */
    public function withMetadata(string $name, string $value): static
    {
        $this->errorMetadata[strtolower($name)][] = $value;

        return $this;
    }

    /**
     * The first detail of the given generated message class, decoded, or null.
     *
     * @template T of Message
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    public function findDetail(string $class): ?Message
    {
        foreach ($this->errorDetails as $detail) {
            if ($detail->is($class)) {
                $message = $detail->unpack();
                if ($message instanceof $class) {
                    return $message;
                }
            }
        }

        return null;
    }
}
