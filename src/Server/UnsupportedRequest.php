<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Server;

/**
 * A request this server cannot answer in any RPC protocol: wrong HTTP
 * method (405) or unknown content type (415). It is answered with a bare
 * HTTP status, as connect-go does.
 *
 * @internal
 */
final class UnsupportedRequest extends \RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers = [],
    ) {
        parent::__construct('unsupported request: HTTP '.$status);
    }
}
