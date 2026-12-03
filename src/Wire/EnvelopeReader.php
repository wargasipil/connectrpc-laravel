<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Wire;

use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;

/**
 * Reads envelopes from a body that arrives in pieces, as a streamed
 * response does: push() each piece, then take whole envelopes with next().
 */
final class EnvelopeReader
{
    private string $buffer = '';

    /**
     * @param int $maxMessageBytes Largest data length allowed in one envelope, 0 for no limit.
     */
    public function __construct(private readonly int $maxMessageBytes = 0)
    {
    }

    public function push(string $bytes): void
    {
        $this->buffer .= $bytes;
    }

    /**
     * The next complete envelope, or null when more bytes are needed.
     *
     * @throws ConnectException resource_exhausted when an envelope is over the limit
     */
    public function next(): ?Envelope
    {
        if (strlen($this->buffer) < 5) {
            return null;
        }
        /** @var array{flags: int, length: int} $head */
        $head = unpack('Cflags/Nlength', $this->buffer);
        $length = $head['length'];
        if ($this->maxMessageBytes > 0 && $length > $this->maxMessageBytes) {
            throw new ConnectException(Code::ResourceExhausted, sprintf(
                'message size %d is larger than configured max %d',
                $length,
                $this->maxMessageBytes,
            ));
        }
        if (strlen($this->buffer) < 5 + $length) {
            return null;
        }
        $data = substr($this->buffer, 5, $length);
        $this->buffer = substr($this->buffer, 5 + $length);

        return new Envelope($head['flags'], $data);
    }

    /**
     * Bytes received that are not part of a complete envelope yet.
     */
    public function buffered(): int
    {
        return strlen($this->buffer);
    }
}
