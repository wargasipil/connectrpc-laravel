<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Wire;

use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;

/**
 * One length-prefixed message of a stream: a flags byte, a 4-byte
 * big-endian length, then the data. Connect streams and gRPC-Web both use it.
 */
final class Envelope
{
    /** The data is compressed with the stream's compression. */
    public const COMPRESSED = 0x01;

    /** Connect: the last message of a stream, holding the end-of-stream JSON. */
    public const END_STREAM = 0x02;

    /** gRPC-Web: the trailers frame, holding the trailers as HTTP/1 header lines. */
    public const TRAILER = 0x80;

    public function __construct(
        public readonly int $flags,
        public readonly string $data,
    ) {
    }

    public function isCompressed(): bool
    {
        return ($this->flags & self::COMPRESSED) !== 0;
    }

    public function isEndStream(): bool
    {
        return ($this->flags & self::END_STREAM) !== 0;
    }

    public function isTrailer(): bool
    {
        return ($this->flags & self::TRAILER) !== 0;
    }

    /**
     * The envelope as bytes.
     */
    public static function encode(int $flags, string $data): string
    {
        return pack('CN', $flags, strlen($data)).$data;
    }

    /**
     * Splits a complete body into its envelopes.
     *
     * @param int $maxMessageBytes Largest data length allowed in one envelope, 0 for no limit.
     *
     * @return list<self>
     *
     * @throws ConnectException invalid_argument for a cut-off envelope,
     *                          resource_exhausted for one over the limit
     */
    public static function decodeAll(string $body, int $maxMessageBytes = 0): array
    {
        $reader = new EnvelopeReader($maxMessageBytes);
        $reader->push($body);
        $envelopes = [];
        while (($envelope = $reader->next()) !== null) {
            $envelopes[] = $envelope;
        }
        if ($reader->buffered() > 0) {
            throw new ConnectException(Code::InvalidArgument, sprintf(
                'protocol error: incomplete envelope: %d bytes left over',
                $reader->buffered(),
            ));
        }

        return $envelopes;
    }
}
