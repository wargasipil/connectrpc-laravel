<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Client;

use Google\Protobuf\Internal\Message;
use Illuminate\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\Codec\Codec;
use Wargasipil\ConnectRpc\Codec\Codecs;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Descriptor\MethodDescriptor;
use Wargasipil\ConnectRpc\Descriptor\StreamType;
use Wargasipil\ConnectRpc\Server\Negotiation;
use Wargasipil\ConnectRpc\Wire\ConnectErrorJson;
use Wargasipil\ConnectRpc\Wire\Envelope;
use Wargasipil\ConnectRpc\Wire\Gzip;
use Wargasipil\ConnectRpc\Wire\Headers;
use Wargasipil\ConnectRpc\Wire\Timeout;

/**
 * Base class of the generated `<Service>Client` classes: calls a Connect
 * server with Laravel's HTTP client, so `Http::fake()` and
 * `Http::assertSent()` work in tests.
 *
 *     $client = new GreetServiceClient('https://api.example.com/api');
 *     $reply = $client->greet(new GreetRequest(['name' => 'Ana']));
 *
 * Every failure is a ConnectException: the server's error, `unavailable`
 * for network errors, `deadline_exceeded` for timeouts.
 */
abstract class ConnectClient
{
    private const USER_AGENT = 'connectrpc-laravel (php)';

    /**
     * @param string        $baseUrl Where the service routes are, such as "https://api.example.com/api".
     * @param Factory|null  $http    The HTTP client factory. Default: Laravel's (the one Http::fake() swaps), or a new one outside Laravel.
     */
    public function __construct(
        protected readonly string $baseUrl,
        protected readonly ClientOptions $options = new ClientOptions(),
        private readonly ?Factory $http = null,
    ) {
    }

    /**
     * Calls a unary method.
     *
     * @return UnaryResponse<Message>
     *
     * @throws ConnectException
     */
    public function callUnary(MethodDescriptor $method, Message $request, ?CallOptions $options = null): UnaryResponse
    {
        $options ??= new CallOptions();
        $codec = $this->codec();
        $data = $codec->encode($request);
        $headers = $this->requestHeaders($options);
        $headers['accept-encoding'] = [$this->options->acceptGzip && Gzip::available() ? 'gzip' : 'identity'];
        $compressed = $this->shouldCompress($data);
        if ($compressed) {
            $data = Gzip::compress($data);
        }
        [$timeoutMs, $deadline] = $this->timeout($options);
        if ($timeoutMs !== null) {
            $headers['connect-timeout-ms'] = [Timeout::encodeConnect($timeoutMs)];
        }
        $url = rtrim($this->baseUrl, '/').$method->path();

        $started = microtime(true);
        try {
            if ($this->options->useGet && $method->allowsGet()) {
                // The order the protocol recommends, so shared caches see
                // the same URL for the same request.
                $query = ['connect' => 'v1'];
                $binary = $codec->name() === 'proto' || $compressed;
                if ($binary) {
                    $query['base64'] = '1';
                }
                if ($compressed) {
                    $query['compression'] = 'gzip';
                }
                $query['encoding'] = $codec->name();
                $query['message'] = $binary ? rtrim(strtr(base64_encode($data), '+/', '-_'), '=') : $data;
                $response = $this->pending($headers, $deadline, false)->get($url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
            } else {
                if ($compressed) {
                    $headers['content-encoding'] = ['gzip'];
                }
                $response = $this->pending($headers, $deadline, false)
                    ->withBody($data, 'application/'.$codec->name())
                    ->post($url);
            }
        } catch (ConnectionException $e) {
            throw $this->connectionError($e, $deadline, $started);
        }

        [$responseHeaders, $trailers] = self::splitTrailers(self::lowercase($response->headers()));
        if ($options->onHeader !== null) {
            ($options->onHeader)($responseHeaders);
        }
        if ($options->onTrailer !== null) {
            ($options->onTrailer)($trailers);
        }

        $body = (string) $response->body();
        $encoding = strtolower(trim($response->header('Content-Encoding')));
        $contentType = Negotiation::canonicalContentType($response->header('Content-Type'));
        if ($response->status() !== 200) {
            throw $this->unaryError($response, $body, $encoding, $contentType, self::merge($responseHeaders, $trailers));
        }
        if (! str_starts_with($contentType, 'application/')) {
            throw new ConnectException(Code::Unknown, sprintf('invalid content-type: "%s"; expecting "application/%s"', $contentType, $codec->name()));
        }
        $responseCodec = $contentType === 'application/json; charset=utf-8' ? 'json' : substr($contentType, strlen('application/'));
        if ($responseCodec !== $codec->name()) {
            throw new ConnectException(Code::Internal, sprintf('invalid content-type: "%s"; expecting "application/%s"', $contentType, $codec->name()));
        }
        $body = $this->decompress($body, $encoding);
        if ($this->options->maxResponseBytes > 0 && strlen($body) > $this->options->maxResponseBytes) {
            throw new ConnectException(Code::ResourceExhausted, sprintf(
                'message size %d is larger than configured max %d',
                strlen($body),
                $this->options->maxResponseBytes,
            ));
        }

        return new UnaryResponse($codec->decode($body, $method->outputClass), $responseHeaders, $trailers);
    }

    /**
     * Calls a server-streaming method. The request is sent now; messages
     * are read while you iterate the returned stream.
     *
     * @return ServerStream<Message>
     *
     * @throws ConnectException
     */
    public function callServerStream(MethodDescriptor $method, Message $request, ?CallOptions $options = null): ServerStream
    {
        if ($method->streamType !== StreamType::ServerStream) {
            throw new ConnectException(Code::Unimplemented, $method->path().' is not a server-streaming method');
        }
        $options ??= new CallOptions();
        $codec = $this->codec();
        $data = $codec->encode($request);
        $headers = $this->requestHeaders($options);
        $headers['accept-encoding'] = ['identity'];
        $headers['connect-accept-encoding'] = [$this->options->acceptGzip && Gzip::available() ? 'gzip' : 'identity'];
        $flags = 0;
        if ($this->shouldCompress($data)) {
            $data = Gzip::compress($data);
            $flags = Envelope::COMPRESSED;
            $headers['connect-content-encoding'] = ['gzip'];
        }
        [$timeoutMs, $deadline] = $this->timeout($options);
        if ($timeoutMs !== null) {
            $headers['connect-timeout-ms'] = [Timeout::encodeConnect($timeoutMs)];
        }
        $url = rtrim($this->baseUrl, '/').$method->path();

        $started = microtime(true);
        try {
            $response = $this->pending($headers, $deadline, true)
                ->withBody(Envelope::encode($flags, $data), 'application/connect+'.$codec->name())
                ->post($url);
        } catch (ConnectionException $e) {
            throw $this->connectionError($e, $deadline, $started);
        }

        $responseHeaders = self::lowercase($response->headers());
        if ($options->onHeader !== null) {
            ($options->onHeader)($responseHeaders);
        }
        if ($response->status() !== 200) {
            $response->toPsrResponse()->getBody()->close();
            throw new ConnectException(
                Code::fromHttpStatus($response->status()),
                'HTTP status '.$response->status().' '.$response->reason(),
                metadata: $responseHeaders,
            );
        }
        $contentType = Negotiation::canonicalContentType($response->header('Content-Type'));
        if (! str_starts_with($contentType, 'application/connect+')) {
            throw new ConnectException(Code::Unknown, sprintf('invalid content-type: "%s"; expecting "application/connect+%s"', $contentType, $codec->name()));
        }
        $responseCodec = $contentType === 'application/connect+json; charset=utf-8' ? 'json' : substr($contentType, strlen('application/connect+'));
        if ($responseCodec !== $codec->name()) {
            throw new ConnectException(Code::Internal, sprintf('invalid content-type: "%s"; expecting "application/connect+%s"', $contentType, $codec->name()));
        }
        $compression = strtolower(trim($response->header('Connect-Content-Encoding')));
        if ($compression !== '' && $compression !== 'identity' && ($compression !== 'gzip' || ! Gzip::available())) {
            throw new ConnectException(Code::Internal, sprintf('unknown encoding "%s": accepted encodings are gzip', $compression));
        }

        return new ServerStream(
            $response->toPsrResponse()->getBody(),
            $responseHeaders,
            $codec,
            $method->outputClass,
            $compression === '' ? 'identity' : $compression,
            $this->options->maxResponseBytes,
            $deadline,
            $options->onTrailer,
        );
    }

    /**
     * The HTTP client factory: the one given, else Laravel's, else a new one.
     */
    protected function http(): Factory
    {
        if ($this->http !== null) {
            return $this->http;
        }
        $container = Container::getInstance();
        if ($container->bound(Factory::class)) {
            return $container->make(Factory::class);
        }

        return new Factory();
    }

    private function codec(): Codec
    {
        return Codecs::get($this->options->codec) ?? throw new \LogicException('unknown codec '.$this->options->codec);
    }

    /**
     * @param array<string, list<string>> $headers
     */
    private function pending(array $headers, ?float $deadline, bool $stream): PendingRequest
    {
        $timeout = 0.0;
        if ($deadline !== null) {
            $timeout = max(0.001, $deadline - microtime(true));
        }
        $guzzle = array_merge([
            'http_errors' => false,
            'decode_content' => false,
            'timeout' => $timeout,
        ], $this->options->httpOptions);
        if ($stream) {
            $guzzle['stream'] = true;
            if ($timeout > 0) {
                $guzzle['read_timeout'] = $timeout;
            }
        }
        $flat = [];
        foreach ($headers as $name => $values) {
            // Canonical case (Connect-Timeout-Ms), as Go and most clients
            // send them. Older Laravel versions look headers up by exact
            // name in Http::assertSent().
            $flat[ucwords($name, '-')] = count($values) === 1 ? $values[0] : $values;
        }

        return $this->http()->withHeaders($flat)->withOptions($guzzle);
    }

    /**
     * Client headers, then call headers, encoded for the wire.
     *
     * @return array<string, list<string>>
     */
    private function requestHeaders(CallOptions $options): array
    {
        $headers = ['user-agent' => [self::USER_AGENT], 'connect-protocol-version' => ['1']];
        foreach ([$this->options->headers, $options->headers] as $set) {
            foreach ($set as $name => $values) {
                $name = strtolower($name);
                $values = array_map(strval(...), (array) $values);
                $headers[$name] = Headers::isBinary($name) ? array_map([Headers::class, 'encodeBinary'], $values) : $values;
            }
        }

        return $headers;
    }

    /**
     * @return array{0: int|null, 1: float|null} timeout in ms and deadline
     */
    private function timeout(CallOptions $options): array
    {
        $ms = $options->timeoutMs ?? $this->options->timeoutMs;
        if ($ms === null) {
            return [null, null];
        }

        return [$ms, microtime(true) + $ms / 1000];
    }

    private function shouldCompress(string $data): bool
    {
        return $this->options->gzipRequests && Gzip::available() && strlen($data) >= $this->options->compressMinBytes;
    }

    private function decompress(string $body, string $encoding): string
    {
        if ($encoding === '' || $encoding === 'identity') {
            return $body;
        }
        if ($encoding !== 'gzip' || ! Gzip::available()) {
            throw new ConnectException(Code::Internal, sprintf('unknown encoding "%s": accepted encodings are gzip', $encoding));
        }

        return Gzip::decompress($body, $this->options->maxResponseBytes);
    }

    /**
     * @param array<string, list<string>> $metadata
     */
    private function unaryError(Response $response, string $body, string $encoding, string $contentType, array $metadata): ConnectException
    {
        $status = $response->status();
        $fallback = new ConnectException(Code::fromHttpStatus($status), 'HTTP status '.$status.' '.$response->reason(), metadata: $metadata);
        if ($contentType !== 'application/json' && $contentType !== 'application/json; charset=utf-8') {
            return $fallback;
        }
        try {
            $body = $this->decompress($body, $encoding);
        } catch (ConnectException) {
            return $fallback;
        }
        $json = json_decode($body, true);
        if (! is_array($json)) {
            return $fallback;
        }
        // No code, or one this client does not know: use the HTTP status.
        if (! is_string($json['code'] ?? null) || Code::tryFrom($json['code']) === null) {
            $json['code'] = Code::fromHttpStatus($status)->value;
        }

        return ConnectErrorJson::fromArray($json, $metadata) ?? $fallback;
    }

    private function connectionError(ConnectionException $e, ?float $deadline, float $started): ConnectException
    {
        $timedOut = ($deadline !== null && microtime(true) >= $deadline - 0.005)
            || str_contains($e->getMessage(), 'cURL error 28');
        if ($timedOut && $deadline !== null) {
            return new ConnectException(Code::DeadlineExceeded, 'deadline exceeded: '.$e->getMessage(), previous: $e);
        }

        // A response PHP could not parse (such as an HTTP status outside
        // 100-599) is not a network problem.
        if (str_contains($e->getMessage(), 'error was encountered while creating the response')) {
            $cause = $e->getPrevious()?->getPrevious();

            return new ConnectException(Code::Unknown, 'invalid HTTP response'.($cause !== null ? ': '.$cause->getMessage() : ''), previous: $e);
        }
        for ($cause = $e->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \InvalidArgumentException) {
                return new ConnectException(Code::Unknown, 'invalid HTTP response: '.$cause->getMessage(), previous: $e);
            }
        }

        return new ConnectException(Code::Unavailable, $e->getMessage(), previous: $e);
    }

    /**
     * @param array<array-key, mixed> $headers
     *
     * @return array<string, list<string>>
     */
    private static function lowercase(array $headers): array
    {
        $out = [];
        foreach ($headers as $name => $values) {
            foreach ((array) $values as $value) {
                if (is_scalar($value)) {
                    $out[strtolower((string) $name)][] = (string) $value;
                }
            }
        }

        return $out;
    }

    /**
     * Separates the "trailer-" headers of a unary Connect response.
     *
     * @param array<string, list<string>> $headers
     *
     * @return array{0: array<string, list<string>>, 1: array<string, list<string>>}
     */
    private static function splitTrailers(array $headers): array
    {
        $plain = [];
        $trailers = [];
        foreach ($headers as $name => $values) {
            if (str_starts_with($name, 'trailer-')) {
                $trailers[substr($name, 8)] = $values;
            } else {
                $plain[$name] = $values;
            }
        }

        return [$plain, $trailers];
    }

    /**
     * @param array<string, list<string>> $a
     * @param array<string, list<string>> $b
     *
     * @return array<string, list<string>>
     */
    private static function merge(array $a, array $b): array
    {
        foreach ($b as $name => $values) {
            $a[$name] = array_merge($a[$name] ?? [], $values);
        }

        return $a;
    }
}
