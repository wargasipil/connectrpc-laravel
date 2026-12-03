<?php

// Calls a connect-go server with the generated PHP client and prints what
// happened as JSON, for interop/client_test.go:
//
//   php interop/php/client.php http://127.0.0.1:PORT

declare(strict_types=1);

use Fixture\V1\CountRequest;
use Fixture\V1\EchoRequest;
use Fixture\V1\EchoServiceClient;
use Fixture\V1\ErrorInfo;
use Fixture\V1\FailRequest;
use Wargasipil\ConnectRpc\Client\CallOptions;
use Wargasipil\ConnectRpc\Client\ClientOptions;
use Wargasipil\ConnectRpc\ConnectException;

require __DIR__.'/../../vendor/autoload.php';

$base = $argv[1] ?? throw new InvalidArgumentException('usage: client.php <base url>');

/**
 * Runs one scenario; an exception becomes {"error": {...}}.
 *
 * @param callable(): array<string, mixed> $scenario
 *
 * @return array<string, mixed>
 */
function scenario(callable $scenario): array
{
    try {
        return $scenario();
    } catch (ConnectException $e) {
        return ['error' => errorInfo($e)];
    } catch (Throwable $e) {
        return ['exception' => get_class($e).': '.$e->getMessage()];
    }
}

/**
 * @return array<string, mixed>
 */
function errorInfo(ConnectException $e): array
{
    $info = $e->findDetail(ErrorInfo::class);

    return [
        'code' => $e->code()->value,
        'message' => $e->rawMessage(),
        'details' => array_map(static fn ($d) => $d->type, $e->details()),
        'reason' => $info?->getReason(),
        'meta' => $e->metadata()['x-error-meta'][0] ?? null,
    ];
}

/**
 * @return array<string, mixed>
 */
function echoCall(EchoServiceClient $client, string $method, EchoRequest $request, ?int $timeoutMs = null): array
{
    $headers = [];
    $trailers = [];
    $options = new CallOptions(
        headers: ['x-test-plain' => 'plain value', 'x-test-data-bin' => "\x09\x08\x07"],
        timeoutMs: $timeoutMs,
        onHeader: function (array $h) use (&$headers): void {
            $headers = $h;
        },
        onTrailer: function (array $t) use (&$trailers): void {
            $trailers = $t;
        },
    );
    $response = $method === 'get' ? $client->get($request, $options) : $client->echo($request, $options);

    return [
        'text' => $response->getText(),
        'number' => (string) $response->getNumber(),
        'blob' => bin2hex($response->getBlob()),
        'codec' => $response->getCodec(),
        'http_method' => $response->getHttpMethod(),
        'timeout_ms' => (int) $response->getTimeoutMs(),
        'test_headers' => iterator_to_array($response->getTestHeaders()),
        'header' => $headers['x-echo-text'][0] ?? null,
        'trailer' => $trailers['x-echo-trailer'][0] ?? null,
    ];
}

/**
 * @return array<string, mixed>
 */
function countCall(EchoServiceClient $client, CountRequest $request, ?int $stopAfter = null): array
{
    $stream = $client->count($request);
    $numbers = [];
    $result = [];
    try {
        foreach ($stream as $message) {
            $numbers[] = $message->getNumber();
            if ($stopAfter !== null && count($numbers) >= $stopAfter) {
                break;
            }
        }
    } catch (ConnectException $e) {
        $result['error'] = errorInfo($e);
    }

    return $result + [
        'numbers' => $numbers,
        'header' => $stream->headers()['x-count'][0] ?? null,
        'trailer' => $stream->trailers()['x-total'][0] ?? null,
    ];
}

$proto = new EchoServiceClient($base);
$json = new EchoServiceClient($base, new ClientOptions(codec: 'json'));
$get = new EchoServiceClient($base, new ClientOptions(useGet: true));
$gzip = new EchoServiceClient($base, new ClientOptions(gzipRequests: true));
$big = str_repeat('compress me ', 500);

$results = [
    'unary_proto' => scenario(fn () => echoCall($proto, 'echo', new EchoRequest(['text' => 'héllo', 'number' => 1 << 40, 'blob' => "\x00\x01\xff"]))),
    'unary_json' => scenario(fn () => echoCall($json, 'echo', new EchoRequest(['text' => 'json', 'number' => 1 << 40, 'blob' => "\x00\x01\xff"]))),
    'get_proto' => scenario(fn () => echoCall($get, 'get', new EchoRequest(['text' => 'cacheable']))),
    'get_json' => scenario(fn () => echoCall(new EchoServiceClient($base, new ClientOptions(codec: 'json', useGet: true)), 'get', new EchoRequest(['text' => 'cacheable json']))),
    'timeout_seen' => scenario(fn () => echoCall($proto, 'echo', new EchoRequest(['text' => 't']), 5000)),
    'timeout_exceeded' => scenario(fn () => echoCall($proto, 'echo', new EchoRequest(['text' => 'slow', 'delay_ms' => 1500]), 300)),
    'gzip' => scenario(fn () => ['same' => echoCall($gzip, 'echo', new EchoRequest(['text' => $big]))['text'] === $big]),
    'stream_proto' => scenario(fn () => countCall($proto, new CountRequest(['count' => 3]))),
    'stream_json' => scenario(fn () => countCall($json, new CountRequest(['count' => 3]))),
    'stream_gzip' => scenario(fn () => countCall($gzip, new CountRequest(['count' => 3]))),
    'stream_error' => scenario(fn () => countCall($proto, new CountRequest(['count' => 2, 'fail_code' => 'resource_exhausted', 'fail_message' => 'out of numbers']))),
    'stream_stop_early' => scenario(fn () => countCall($proto, new CountRequest(['count' => 50, 'delay_ms' => 20]), 2)),
    'error_proto' => scenario(fn () => ['response' => $proto->fail(new FailRequest(['code' => 'not_found', 'message' => 'no such thing ✓', 'with_detail' => true]))->getText()]),
    'error_json' => scenario(fn () => ['response' => $json->fail(new FailRequest(['code' => 'permission_denied', 'message' => 'nope', 'with_detail' => true]))->getText()]),
    'unavailable' => scenario(fn () => echoCall(new EchoServiceClient('http://127.0.0.1:1'), 'echo', new EchoRequest(['text' => 'x']))),
];

echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
