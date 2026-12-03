<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Client;

use Google\Protobuf\Internal\Message;
use Psr\Http\Message\StreamInterface;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\Codec\Codec;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Wire\ConnectErrorJson;
use Wargasipil\ConnectRpc\Wire\EnvelopeReader;
use Wargasipil\ConnectRpc\Wire\Gzip;

/**
 * The messages of a server-streaming call, read from the connection one by
 * one as you iterate (the response is never buffered whole):
 *
 *     foreach ($client->watch($request) as $update) { ... }
 *
 * A ConnectException is thrown while iterating when the server ends the
 * stream with an error. trailers() are known once iteration has finished.
 * A stream can be iterated only once.
 *
 * @template T of Message
 *
 * @implements \IteratorAggregate<int, T>
 */
final class ServerStream implements \IteratorAggregate
{
    private const READ_SIZE = 8192;

    /** @var array<string, list<string>> */
    private array $trailers = [];

    private bool $started = false;

    private bool $closed = false;

    /**
     * @param array<string, list<string>>                         $headers
     * @param class-string<T>                                     $outputClass
     * @param (\Closure(array<string, list<string>>): void)|null $onTrailer
     *
     * @internal created by ConnectClient
     */
    public function __construct(
        private readonly StreamInterface $body,
        private readonly array $headers,
        private readonly Codec $codec,
        private readonly string $outputClass,
        private readonly string $compression,
        private readonly int $maxMessageBytes,
        private readonly ?float $deadline,
        private readonly ?\Closure $onTrailer = null,
    ) {
    }

    /**
     * Response headers, lowercase names.
     *
     * @return array<string, list<string>>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * Response trailers, lowercase names. Empty until the stream has ended.
     *
     * @return array<string, list<string>>
     */
    public function trailers(): array
    {
        return $this->trailers;
    }

    /**
     * Stops reading and closes the connection. Leaving a foreach early
     * does the same.
     */
    public function close(): void
    {
        $this->closed = true;
        $this->body->close();
    }

    /**
     * @return \Generator<int, T>
     */
    public function getIterator(): \Generator
    {
        if ($this->started) {
            throw new \LogicException('a server stream can be iterated only once');
        }
        $this->started = true;
        $reader = new EnvelopeReader($this->maxMessageBytes);
        try {
            while (true) {
                if ($this->closed) {
                    return;
                }
                $envelope = $reader->next();
                if ($envelope !== null) {
                    $data = $envelope->data;
                    if ($envelope->isCompressed()) {
                        if ($this->compression !== 'gzip') {
                            throw new ConnectException(Code::Internal, 'protocol error: received compressed message without compression');
                        }
                        $data = Gzip::decompress($data, $this->maxMessageBytes);
                    }
                    if ($envelope->isEndStream()) {
                        $this->endStream($data);

                        return;
                    }
                    yield $this->codec->decode($data, $this->outputClass);

                    continue;
                }
                if ($this->deadline !== null && microtime(true) >= $this->deadline) {
                    throw new ConnectException(Code::DeadlineExceeded, 'deadline exceeded');
                }
                if ($this->body->eof()) {
                    break;
                }
                try {
                    $chunk = $this->body->read(self::READ_SIZE);
                } catch (\RuntimeException $e) {
                    // A read that timed out at (or, with coarse OS timers,
                    // just before) the deadline is the deadline passing.
                    if ($this->deadline !== null
                        && ($this->body->getMetadata('timed_out') === true || microtime(true) >= $this->deadline - 0.05)) {
                        throw new ConnectException(Code::DeadlineExceeded, 'deadline exceeded', previous: $e);
                    }
                    throw new ConnectException(Code::Unavailable, 'read response: '.$e->getMessage(), previous: $e);
                }
                if ($chunk === '') {
                    usleep(1000);

                    continue;
                }
                $reader->push($chunk);
            }
            throw new ConnectException(Code::Internal, $reader->buffered() > 0
                ? 'protocol error: incomplete envelope at end of stream'
                : 'protocol error: missing end-of-stream message');
        } finally {
            $this->body->close();
        }
    }

    private function endStream(string $data): void
    {
        $json = json_decode($data === '' ? '{}' : $data, true);
        if (! is_array($json)) {
            throw new ConnectException(Code::Internal, 'protocol error: invalid end-of-stream message');
        }
        $trailers = [];
        $metadata = $json['metadata'] ?? [];
        foreach (is_array($metadata) ? $metadata : [] as $name => $values) {
            foreach (is_array($values) ? $values : [$values] as $value) {
                if (is_scalar($value)) {
                    $trailers[strtolower((string) $name)][] = (string) $value;
                }
            }
        }
        $this->trailers = $trailers;
        if ($this->onTrailer !== null) {
            ($this->onTrailer)($trailers);
        }
        if (isset($json['error'])) {
            $errorJson = $json['error'];
            if (is_array($errorJson) && ! is_string($errorJson['code'] ?? null)) {
                // An error without a code is still an error.
                $errorJson['code'] = Code::Unknown->value;
            }
            $error = ConnectErrorJson::fromArray($errorJson, $trailers)
                ?? new ConnectException(Code::Unknown, 'protocol error: invalid end-of-stream error', metadata: $trailers);

            throw $error;
        }
    }
}
