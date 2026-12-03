<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Client;

/**
 * Settings of one call.
 */
final class CallOptions
{
    /**
     * @param array<string, string|list<string>>                 $headers   Request headers for this call. For a "-bin" name, pass raw bytes.
     * @param int|null                                          $timeoutMs Timeout in milliseconds, sent to the server as Connect-Timeout-Ms. null uses the client's.
     * @param (\Closure(array<string, list<string>>): void)|null $onHeader  Called with the response headers (also when the call fails).
     * @param (\Closure(array<string, list<string>>): void)|null $onTrailer Called with the response trailers (also when the call fails).
     */
    public function __construct(
        public readonly array $headers = [],
        public readonly ?int $timeoutMs = null,
        public readonly ?\Closure $onHeader = null,
        public readonly ?\Closure $onTrailer = null,
    ) {
    }
}
