<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Conformance;

use Connectrpc\Conformance\V1\ClientCompatRequest;
use Connectrpc\Conformance\V1\ClientCompatResponse;
use Connectrpc\Conformance\V1\ClientErrorResult;
use Connectrpc\Conformance\V1\ClientResponseResult;
use Connectrpc\Conformance\V1\Codec;
use Connectrpc\Conformance\V1\Compression;
use Connectrpc\Conformance\V1\ConformancePayload;
use Connectrpc\Conformance\V1\ConformanceServiceClient;
use Connectrpc\Conformance\V1\Error;
use Connectrpc\Conformance\V1\Header;
use Connectrpc\Conformance\V1\IdempotentUnaryRequest;
use Connectrpc\Conformance\V1\Protocol;
use Connectrpc\Conformance\V1\ServerStreamRequest;
use Connectrpc\Conformance\V1\StreamType;
use Connectrpc\Conformance\V1\UnaryRequest;
use Connectrpc\Conformance\V1\UnimplementedRequest;
use Google\Protobuf\Any;
use Google\Protobuf\Internal\Message;
use Wargasipil\ConnectRpc\Client\CallOptions;
use Wargasipil\ConnectRpc\Client\ClientOptions;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;

/**
 * The client under test: makes the call one ClientCompatRequest describes
 * with the generated ConformanceServiceClient, and reports what came back.
 */
final class ConformanceClient
{
    private const SERVICE = 'connectrpc.conformance.v1.ConformanceService';

    public static function run(ClientCompatRequest $request): ClientCompatResponse
    {
        $response = new ClientCompatResponse(['test_name' => $request->getTestName()]);
        try {
            $response->setResponse(self::call($request));
        } catch (\Throwable $e) {
            // Not an RPC error: the test case could not be run.
            $response->setError(new ClientErrorResult(['message' => get_class($e).': '.$e->getMessage()]));
        }

        return $response;
    }

    private static function call(ClientCompatRequest $request): ClientResponseResult
    {
        if ($request->getProtocol() !== Protocol::PROTOCOL_CONNECT) {
            throw new \InvalidArgumentException('only the Connect protocol is supported');
        }
        if (($request->hasService() ? $request->getService() : self::SERVICE) !== self::SERVICE) {
            throw new \InvalidArgumentException('unknown service '.$request->getService());
        }
        $compression = $request->getCompression();
        if (! in_array($compression, [Compression::COMPRESSION_UNSPECIFIED, Compression::COMPRESSION_IDENTITY, Compression::COMPRESSION_GZIP], true)) {
            throw new \InvalidArgumentException('unsupported compression '.$compression);
        }

        $client = new ConformanceServiceClient(
            'http://'.$request->getHost().':'.$request->getPort(),
            new ClientOptions(
                codec: $request->getCodec() === Codec::CODEC_JSON ? 'json' : 'proto',
                gzipRequests: $compression === Compression::COMPRESSION_GZIP,
                maxResponseBytes: $request->getMessageReceiveLimit(),
                useGet: $request->getUseGetHttpMethod(),
                compressMinBytes: 0,
            ),
        );

        $result = new ClientResponseResult();
        $headers = [];
        foreach ($request->getRequestHeaders() as $header) {
            /** @var Header $header */
            $headers[$header->getName()] = iterator_to_array($header->getValue(), false);
        }
        $options = new CallOptions(
            headers: $headers,
            timeoutMs: $request->hasTimeoutMs() ? $request->getTimeoutMs() : null,
            onHeader: static function (array $headers) use ($result): void {
                $result->setResponseHeaders(self::headerList($headers));
            },
            onTrailer: static function (array $trailers) use ($result): void {
                $result->setResponseTrailers(self::headerList($trailers));
            },
        );

        $messages = iterator_to_array($request->getRequestMessages());
        if (count($messages) !== 1) {
            throw new \InvalidArgumentException('expected one request message, got '.count($messages));
        }
        /** @var Any $any */
        $any = $messages[0];
        $message = $any->unpack();
        $method = $request->hasMethod() ? $request->getMethod() : '';

        $payloads = [];
        try {
            if ($request->getStreamType() === StreamType::STREAM_TYPE_SERVER_STREAM) {
                $stream = $client->serverStream(self::expect($message, ServerStreamRequest::class), $options);
                $limit = $request->getCancel()?->getAfterNumResponses() ?? 0;
                foreach ($stream as $reply) {
                    $payloads[] = $reply->getPayload() ?? new ConformancePayload();
                    if ($limit > 0 && count($payloads) >= $limit) {
                        // Cancelling a stream is closing it.
                        $stream->close();
                        throw new ConnectException(Code::Canceled, 'canceled after '.$limit.' responses');
                    }
                }
            } elseif ($method === 'Unimplemented') {
                $client->unimplemented(self::expect($message, UnimplementedRequest::class), $options);
            } else {
                $payloads[] = match ($method) {
                    'Unary' => $client->unary(self::expect($message, UnaryRequest::class), $options)->getPayload() ?? new ConformancePayload(),
                    'IdempotentUnary' => $client->idempotentUnary(self::expect($message, IdempotentUnaryRequest::class), $options)->getPayload() ?? new ConformancePayload(),
                    default => throw new \InvalidArgumentException('unsupported method '.$method),
                };
            }
        } catch (ConnectException $e) {
            $details = [];
            foreach ($e->details() as $detail) {
                $details[] = new Any(['type_url' => 'type.googleapis.com/'.$detail->type, 'value' => $detail->value]);
            }
            $result->setError(new Error([
                'code' => $e->code()->grpcCode(),
                'message' => $e->rawMessage(),
                'details' => $details,
            ]));
        }
        $result->setPayloads($payloads);

        return $result;
    }

    /**
     * @template T of Message
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function expect(Message $message, string $class): Message
    {
        if (! $message instanceof $class) {
            throw new \InvalidArgumentException('expected '.$class.', got '.get_class($message));
        }

        return $message;
    }

    /**
     * @param array<string, list<string>> $headers
     *
     * @return list<Header>
     */
    private static function headerList(array $headers): array
    {
        $list = [];
        foreach ($headers as $name => $values) {
            $list[] = new Header(['name' => $name, 'value' => $values]);
        }

        return $list;
    }
}
