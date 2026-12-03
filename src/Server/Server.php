<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Server;

use Google\Protobuf\Internal\Message;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\Codec\JsonCodec;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Context;
use Wargasipil\ConnectRpc\Descriptor\MethodDescriptor;
use Wargasipil\ConnectRpc\Descriptor\StreamType;
use Wargasipil\ConnectRpc\Protocol;
use Wargasipil\ConnectRpc\Wire\Envelope;
use Wargasipil\ConnectRpc\Wire\Gzip;

/**
 * Runs one RPC: reads the request in its protocol, calls the handler
 * method, and writes the response or the error.
 *
 * Laravel's ConnectController calls it for every Connect route. It has no
 * Laravel routing in it, so it can also be used from other code.
 */
final class Server
{
    private readonly ExceptionMapper $mapper;

    private readonly Responder $responder;

    public function __construct(
        private readonly Container $container,
        private readonly ServerOptions $options = new ServerOptions(),
    ) {
        $this->mapper = new ExceptionMapper($options->debug);
        $this->responder = new Responder($options);
    }

    public function options(): ServerOptions
    {
        return $this->options;
    }

    /**
     * Serves one call of $method with an instance of $handlerClass, made by
     * the container (so its constructor can ask for services).
     *
     * @param class-string $handlerClass
     */
    public function handle(Request $request, MethodDescriptor $method, string $handlerClass): SymfonyResponse
    {
        try {
            $negotiation = Negotiation::fromRequest($request, $method);
        } catch (UnsupportedRequest $e) {
            return new Response('', $e->status, $e->headers);
        }

        $ctx = null;
        try {
            if ($negotiation->error !== null) {
                throw $negotiation->error;
            }
            $start = $request->server->get('REQUEST_TIME_FLOAT');
            $start = is_numeric($start) ? (float) $start : microtime(true);
            $ctx = new Context(
                $request,
                $method,
                $negotiation->protocol,
                $negotiation->codec->name(),
                $negotiation->timeoutMs === null ? null : $start + $negotiation->timeoutMs / 1000,
                $negotiation->timeoutMs,
            );
            if (! $method->isSupported()) {
                throw new ConnectException(Code::Unimplemented, sprintf(
                    '%s: %s methods are not supported by this server',
                    $method->path(),
                    $method->streamType === StreamType::ClientStream ? 'client-streaming' : 'bidirectional-streaming',
                ));
            }
            $input = $this->readMessage($request, $negotiation, $method);
            if ($ctx->deadlineExceeded()) {
                throw new ConnectException(Code::DeadlineExceeded, 'deadline exceeded');
            }

            $handler = $this->container->make($handlerClass);
            $phpMethod = $method->phpMethod;
            if (! method_exists($handler, $phpMethod)) {
                throw new ConnectException(Code::Unimplemented, $method->path().' is not implemented');
            }
            $result = $handler->{$phpMethod}($input, $ctx);

            if ($method->streamType === StreamType::Unary) {
                if (! $result instanceof $method->outputClass) {
                    throw new ConnectException(Code::Internal, sprintf(
                        'handler returned %s, want %s',
                        get_debug_type($result),
                        $method->outputClass,
                    ));
                }
                if ($ctx->deadlineExceeded()) {
                    throw new ConnectException(Code::DeadlineExceeded, 'deadline exceeded');
                }

                return $this->responder->unary($negotiation, $result, $ctx);
            }

            if (! is_iterable($result)) {
                throw new ConnectException(Code::Internal, sprintf(
                    'handler returned %s, want an iterable of %s',
                    get_debug_type($result),
                    $method->outputClass,
                ));
            }
            $messages = $result instanceof \Generator ? $result : self::generate($result);
            // Run the handler up to its first message, so headers it sets
            // before that are sent, and an early error is a plain error.
            $messages->current();

            return $this->responder->stream(
                $negotiation,
                $messages,
                $ctx,
                $method->outputClass,
                fn (\Throwable $e): ConnectException => $this->toConnectException($e, true),
            );
        } catch (\Throwable $e) {
            return $this->responder->error($negotiation, $this->toConnectException($e, true), $ctx);
        }
    }

    /**
     * An error response for a call that failed before its handler ran, for
     * example in route middleware (authentication, throttling). The error
     * is not reported again: Laravel already did.
     */
    public function errorResponse(Request $request, MethodDescriptor $method, \Throwable $error): SymfonyResponse
    {
        try {
            $negotiation = Negotiation::fromRequest($request, $method);
        } catch (UnsupportedRequest) {
            $negotiation = new Negotiation(Protocol::Connect, false, false, new JsonCodec(), 'application/json');
        }

        return $this->responder->error($negotiation, $this->toConnectException($error, false), null);
    }

    /**
     * Maps an exception to its ConnectException, reporting unexpected ones
     * to Laravel's exception handler (the log).
     */
    public function toConnectException(\Throwable $e, bool $report): ConnectException
    {
        if ($report && ExceptionMapper::shouldReport($e) && $this->container->bound(ExceptionHandler::class)) {
            try {
                $this->container->make(ExceptionHandler::class)->report($e);
            } catch (\Throwable) {
                // Reporting must never break the response.
            }
        }

        return $this->mapper->map($e);
    }

    private function readMessage(Request $request, Negotiation $n, MethodDescriptor $method): Message
    {
        if ($n->get) {
            $data = $n->query['message'] ?? '';
            if (($n->query['base64'] ?? '') === '1') {
                $decoded = base64_decode(str_pad(strtr($data, '-_', '+/'), (int) (ceil(strlen($data) / 4) * 4), '='), true);
                if ($decoded === false) {
                    throw new ConnectException(Code::InvalidArgument, 'invalid base64 in message parameter');
                }
                $data = $decoded;
            }

            return $n->codec->decode($this->decompress($this->checkSize($data), $n->requestCompression), $method->inputClass);
        }

        $body = $request->getContent();
        if ($n->text) {
            $body = self::decodeText($body);
        }
        if (! $n->streaming) {
            return $n->codec->decode($this->decompress($this->checkSize($body), $n->requestCompression), $method->inputClass);
        }

        $envelopes = Envelope::decodeAll($body, $this->options->maxMessageBytes);
        foreach ($envelopes as $envelope) {
            if ($envelope->isTrailer() || $envelope->isEndStream()) {
                throw new ConnectException(Code::InvalidArgument, 'protocol error: unexpected end-of-stream or trailers frame in request');
            }
        }
        if ($envelopes === []) {
            throw new ConnectException(Code::Unimplemented, 'protocol error: missing request message');
        }
        if (count($envelopes) > 1) {
            throw new ConnectException(Code::Unimplemented, 'protocol error: more than one request message for a '
                .($method->streamType === StreamType::Unary ? 'unary' : 'server-streaming').' method');
        }
        $envelope = $envelopes[0];
        $data = $envelope->data;
        if ($envelope->isCompressed()) {
            if ($n->requestCompression === 'identity') {
                throw new ConnectException(Code::Internal, 'protocol error: received compressed message without compression support');
            }
            $data = $this->decompress($data, $n->requestCompression);
        }

        return $n->codec->decode($data, $method->inputClass);
    }

    private function checkSize(string $data): string
    {
        $max = $this->options->maxMessageBytes;
        if ($max > 0 && strlen($data) > $max) {
            throw new ConnectException(Code::ResourceExhausted, sprintf(
                'message size %d is larger than configured max %d',
                strlen($data),
                $max,
            ));
        }

        return $data;
    }

    private function decompress(string $data, string $compression): string
    {
        if ($compression !== 'gzip') {
            return $data;
        }
        // A message is limited by its size after decompression too, as in
        // other Connect servers.
        $limits = array_filter([$this->options->maxMessageBytes, $this->options->maxDecompressedBytes], static fn (int $n): bool => $n > 0);

        return Gzip::decompress($data, $limits === [] ? 0 : min($limits));
    }

    /**
     * Decodes a grpc-web-text body: base64, possibly several padded pieces
     * one after another.
     */
    private static function decodeText(string $body): string
    {
        $body = (string) preg_replace('/\s+/', '', $body);
        $out = '';
        foreach (preg_split('/(?<==)(?=[^=])/', $body) ?: [] as $piece) {
            if ($piece === '') {
                continue;
            }
            $decoded = base64_decode($piece, true);
            if ($decoded === false) {
                throw new ConnectException(Code::InvalidArgument, 'protocol error: invalid base64 in grpc-web-text body');
            }
            $out .= $decoded;
        }

        return $out;
    }

    /**
     * @param iterable<mixed> $items
     *
     * @return \Generator<mixed, mixed, mixed, void>
     */
    private static function generate(iterable $items): \Generator
    {
        yield from $items;
    }
}
