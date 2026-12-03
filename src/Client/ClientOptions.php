<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Client;

/**
 * Settings of a typed client, shared by all its calls.
 */
final class ClientOptions
{
    /**
     * @param string                              $codec            "proto" (binary, the default) or "json".
     * @param bool                                $gzipRequests     Compress request messages of at least $compressMinBytes with gzip (needs ext-zlib).
     * @param bool                                $acceptGzip       Ask the server for gzip-compressed responses (needs ext-zlib).
     * @param int|null                            $timeoutMs        Timeout of calls that set none, in milliseconds. null for none.
     * @param array<string, string|list<string>>  $headers          Headers sent with every call.
     * @param int                                 $maxResponseBytes Largest response message after decompression, 0 for no limit.
     * @param bool                                $useGet           Call methods marked NO_SIDE_EFFECTS with HTTP GET (cacheable).
     * @param int                                 $compressMinBytes Requests smaller than this are sent uncompressed.
     * @param array<string, mixed>                $httpOptions      Extra Guzzle request options, such as "verify", "proxy" or "connect_timeout".
     */
    public function __construct(
        public readonly string $codec = 'proto',
        public readonly bool $gzipRequests = false,
        public readonly bool $acceptGzip = true,
        public readonly ?int $timeoutMs = null,
        public readonly array $headers = [],
        public readonly int $maxResponseBytes = 0,
        public readonly bool $useGet = false,
        public readonly int $compressMinBytes = 1024,
        public readonly array $httpOptions = [],
    ) {
        if ($codec !== 'proto' && $codec !== 'json') {
            throw new \InvalidArgumentException('codec must be "proto" or "json", got "'.$codec.'"');
        }
    }
}
