<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Server;

/**
 * Limits and switches of the server. In Laravel they come from
 * config/connect.php.
 */
final class ServerOptions
{
    /**
     * @param int  $maxMessageBytes      Largest request message (the body of a unary call, or one envelope), checked as it arrives and again after decompression. 0 for no limit.
     * @param int  $maxDecompressedBytes Hard cap on the bytes gzip decompression may produce (gzip bombs). 0 for no limit.
     * @param bool $debug                Send the real message of unexpected exceptions to clients (otherwise "internal error").
     * @param int  $compressMinBytes     Responses smaller than this are not compressed, even when the client accepts gzip.
     */
    public function __construct(
        public readonly int $maxMessageBytes = 4 * 1024 * 1024,
        public readonly int $maxDecompressedBytes = 4 * 1024 * 1024,
        public readonly bool $debug = false,
        public readonly int $compressMinBytes = 1024,
    ) {
    }

    /**
     * @param array<string, mixed> $config The "connect" config array.
     */
    public static function fromConfig(array $config, bool $appDebug = false): self
    {
        $debug = $config['debug'] ?? null;

        return new self(
            maxMessageBytes: self::int($config['max_message_size'] ?? null, 4 * 1024 * 1024),
            maxDecompressedBytes: self::int($config['max_decompressed_size'] ?? null, 4 * 1024 * 1024),
            debug: $debug === null ? $appDebug : (bool) $debug,
            compressMinBytes: self::int($config['compress_min_bytes'] ?? null, 1024),
        );
    }

    private static function int(mixed $value, int $default): int
    {
        return is_numeric($value) ? max(0, (int) $value) : $default;
    }
}
