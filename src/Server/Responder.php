<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Server;

use Google\Protobuf\Internal\Message;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Context;
use Wargasipil\ConnectRpc\Protocol;
use Wargasipil\ConnectRpc\Wire\ConnectErrorJson;
use Wargasipil\ConnectRpc\Wire\Envelope;
use Wargasipil\ConnectRpc\Wire\Gzip;
use Wargasipil\ConnectRpc\Wire\GrpcStatus;
use Wargasipil\ConnectRpc\Wire\Headers;

/**
 * Writes RPC responses in the negotiated protocol: Connect unary, Connect
 * streaming, or gRPC-Web (binary or text).
 *
 * @internal
 */
final class Responder
{
    public function __construct(private readonly ServerOptions $options)
    {
    }

    /**
     * A successful unary response.
     */
    public function unary(Negotiation $n, Message $message, Context $ctx): Response
    {
        $data = $n->codec->encode($message);
        $headers = $this->baseHeaders($n, $ctx->responseHeaders());

        if ($n->protocol === Protocol::GrpcWeb) {
            [$flags, $data] = $this->compressEnveloped($n, $data);
            $body = Envelope::encode($flags, $data)
                .$this->trailerFrame(self::merge($ctx->responseTrailers(), GrpcStatus::trailers(null)));

            return new Response($n->text ? base64_encode($body) : $body, 200, Headers::sanitize($headers));
        }

        if ($n->streaming) {
            // A unary method called with a streaming content type never gets
            // here: negotiation refuses it. Kept for completeness.
            [$flags, $data] = $this->compressEnveloped($n, $data);

            return new Response(Envelope::encode($flags, $data).$this->endStream(null, $ctx->responseTrailers()), 200, Headers::sanitize($headers));
        }

        if ($n->responseCompression === 'gzip' && strlen($data) >= $this->options->compressMinBytes) {
            $data = Gzip::compress($data);
            $headers['content-encoding'] = ['gzip'];
        }
        foreach ($ctx->responseTrailers() as $name => $values) {
            $headers['trailer-'.$name] = $values;
        }

        return new Response($data, 200, Headers::sanitize($headers));
    }

    /**
     * An error response. $ctx is null when the error came before the call
     * started (bad headers, middleware).
     */
    public function error(Negotiation $n, ConnectException $error, ?Context $ctx): Response
    {
        $metadata = array_filter(
            $error->metadata(),
            static fn (string $name): bool => ! Headers::isProtocolHeader($name),
            ARRAY_FILTER_USE_KEY,
        );
        $userHeaders = $ctx?->responseHeaders() ?? [];
        $trailers = $ctx?->responseTrailers() ?? [];

        if ($n->protocol === Protocol::GrpcWeb) {
            $allTrailers = self::merge(self::merge($trailers, $metadata), GrpcStatus::trailers($error));
            $headers = $this->baseHeaders($n, $userHeaders);
            if ($userHeaders === []) {
                // Trailers-only response: the status goes in the HTTP headers, the body is empty.
                return new Response('', 200, Headers::sanitize(self::merge($headers, $allTrailers)));
            }
            $body = $this->trailerFrame($allTrailers);

            return new Response($n->text ? base64_encode($body) : $body, 200, Headers::sanitize($headers));
        }

        if ($n->streaming) {
            $headers = $this->baseHeaders($n, $userHeaders);

            return new Response($this->endStream($error, self::merge($trailers, $metadata)), 200, Headers::sanitize($headers));
        }

        $headers = self::merge($userHeaders, $metadata);
        foreach ($trailers as $name => $values) {
            $headers['trailer-'.$name] = $values;
        }
        $headers['content-type'] = ['application/json'];
        $headers['accept-encoding'] = [implode(',', Negotiation::supportedCompressions())];
        if ($n->get) {
            $headers['vary'] = ['Accept-Encoding'];
        }

        return new Response(ConnectErrorJson::encode($error), $error->code()->httpStatus(), Headers::sanitize($headers));
    }

    /**
     * A server-streaming response. The generator has already been started
     * (its first item is current), so headers it set before the first
     * message are included.
     *
     * @param \Generator<mixed, Message|null, mixed, mixed> $messages
     * @param \Closure(\Throwable): ConnectException       $mapError
     */
    public function stream(Negotiation $n, \Generator $messages, Context $ctx, string $outputClass, \Closure $mapError): StreamedResponse
    {
        $headers = $this->baseHeaders($n, $ctx->responseHeaders());
        $headers['x-accel-buffering'] = ['no'];
        $headers['cache-control'] = ['no-cache, no-store'];
        $ctx->markHeadersSent();

        $write = function (string $frame) use ($n): void {
            echo $n->text ? base64_encode($frame) : $frame;
            self::flush();
        };

        $callback = function () use ($n, $messages, $ctx, $outputClass, $mapError, $write): void {
            self::prepareOutputBuffers();
            self::flush();
            $error = null;
            try {
                while ($messages->valid()) {
                    $message = $messages->current();
                    if ($message !== null) {
                        if ($ctx->deadlineExceeded()) {
                            throw new ConnectException(Code::DeadlineExceeded, 'deadline exceeded');
                        }
                        if (! $message instanceof $outputClass) {
                            throw new ConnectException(Code::Internal, sprintf(
                                'handler yielded %s, want %s',
                                get_debug_type($message),
                                $outputClass,
                            ));
                        }
                        [$flags, $data] = $this->compressEnveloped($n, $n->codec->encode($message));
                        $write(Envelope::encode($flags, $data));
                        if (connection_aborted() === 1) {
                            return;
                        }
                    } else {
                        self::flush();
                    }
                    $messages->next();
                }
                if ($ctx->deadlineExceeded()) {
                    throw new ConnectException(Code::DeadlineExceeded, 'deadline exceeded');
                }
            } catch (\Throwable $e) {
                $error = $mapError($e);
            }
            $metadata = $error === null ? [] : array_filter(
                $error->metadata(),
                static fn (string $name): bool => ! Headers::isProtocolHeader($name),
                ARRAY_FILTER_USE_KEY,
            );
            $trailers = self::merge($ctx->responseTrailers(), $metadata);
            if ($n->protocol === Protocol::GrpcWeb) {
                $write($this->trailerFrame(self::merge($trailers, GrpcStatus::trailers($error))));
            } else {
                $write($this->endStream($error, $trailers));
            }
        };

        return new StreamedResponse($callback, 200, Headers::sanitize($headers));
    }

    /**
     * Protocol headers plus the handler's headers.
     *
     * @param array<string, list<string>> $userHeaders
     *
     * @return array<string, list<string>>
     */
    private function baseHeaders(Negotiation $n, array $userHeaders): array
    {
        $headers = array_filter(
            $userHeaders,
            static fn (string $name): bool => ! Headers::isProtocolHeader($name),
            ARRAY_FILTER_USE_KEY,
        );
        $headers['content-type'] = [$n->contentType];
        $headers[$n->acceptCompressionHeader()] = [implode(',', Negotiation::supportedCompressions())];
        if (($n->streaming || $n->protocol === Protocol::GrpcWeb) && $n->responseCompression !== 'identity') {
            $headers[$n->compressionHeader()] = [$n->responseCompression];
        }
        if ($n->get) {
            $headers['vary'] = ['Accept-Encoding'];
        }

        return $headers;
    }

    /**
     * @return array{0: int, 1: string} envelope flags and data
     */
    private function compressEnveloped(Negotiation $n, string $data): array
    {
        if ($n->responseCompression === 'gzip' && strlen($data) >= $this->options->compressMinBytes) {
            return [Envelope::COMPRESSED, Gzip::compress($data)];
        }

        return [0, $data];
    }

    /**
     * @param array<string, list<string>> $trailers
     */
    private function trailerFrame(array $trailers): string
    {
        return Envelope::encode(Envelope::TRAILER, Headers::formatTrailerBlock(Headers::sanitize($trailers)));
    }

    /**
     * The Connect end-of-stream message.
     *
     * @param array<string, list<string>> $trailers
     */
    private function endStream(?ConnectException $error, array $trailers): string
    {
        $end = [];
        if ($error !== null) {
            $end['error'] = ConnectErrorJson::toArray($error);
        }
        if ($trailers !== []) {
            $end['metadata'] = $trailers;
        }

        return Envelope::encode(Envelope::END_STREAM, $end === [] ? '{}' : ConnectErrorJson::json($end));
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

    /**
     * Ends the output buffers PHP itself started (php.ini output_buffering),
     * so each message leaves the server when it is written. Buffers with a
     * callback (a test capturing output, a framework) are kept and flushed
     * instead.
     */
    private static function prepareOutputBuffers(): void
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return;
        }
        while (ob_get_level() > 0) {
            $status = ob_get_status();
            if (($status['name'] ?? '') !== 'default output handler'
                || (($status['flags'] ?? 0) & PHP_OUTPUT_HANDLER_REMOVABLE) === 0
                || ! @ob_end_flush()) {
                return;
            }
        }
    }

    private static function flush(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }
}
