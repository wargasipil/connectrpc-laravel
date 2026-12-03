<?php

// The conformance client: reads test cases (ClientCompatRequest) from stdin
// and writes results (ClientCompatResponse) to stdout, each prefixed with
// its length as a 4-byte big-endian number. It exits at the end of stdin.
//
//   connectconformance --mode client --conf conformance/client-config.yaml -- php conformance/client/client.php

declare(strict_types=1);

use Connectrpc\Conformance\V1\ClientCompatRequest;
use Wargasipil\ConnectRpc\Conformance\ConformanceClient;

require __DIR__.'/../../vendor/autoload.php';

// Any.unpack() needs the message types in the descriptor pool.
GPBMetadata\Connectrpc\Conformance\V1\ClientCompat::initOnce();

$read = static function (int $length): ?string {
    $data = '';
    while (strlen($data) < $length) {
        $chunk = fread(STDIN, $length - strlen($data));
        if ($chunk === false || $chunk === '') {
            return null;
        }
        $data .= $chunk;
    }

    return $data;
};

while (($size = $read(4)) !== null) {
    $length = unpack('N', $size)[1];
    $data = $length === 0 ? '' : $read($length);
    if ($data === null) {
        fwrite(STDERR, "conformance client: stdin ended in the middle of a message\n");
        exit(1);
    }
    $request = new ClientCompatRequest();
    $request->mergeFromString($data);
    $out = ConformanceClient::run($request)->serializeToString();
    fwrite(STDOUT, pack('N', strlen($out)).$out);
    fflush(STDOUT);
}
