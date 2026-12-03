<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Conformance;

use Connectrpc\Conformance\V1\ConformancePayload;
use Connectrpc\Conformance\V1\ConformancePayload\ConnectGetInfo;
use Connectrpc\Conformance\V1\ConformancePayload\RequestInfo;
use Connectrpc\Conformance\V1\ConformanceServiceInterface;
use Connectrpc\Conformance\V1\Error;
use Connectrpc\Conformance\V1\Header;
use Connectrpc\Conformance\V1\IdempotentUnaryRequest;
use Connectrpc\Conformance\V1\IdempotentUnaryResponse;
use Connectrpc\Conformance\V1\ServerStreamRequest;
use Connectrpc\Conformance\V1\ServerStreamResponse;
use Connectrpc\Conformance\V1\StreamResponseDefinition;
use Connectrpc\Conformance\V1\UnaryRequest;
use Connectrpc\Conformance\V1\UnaryResponse;
use Connectrpc\Conformance\V1\UnaryResponseDefinition;
use Connectrpc\Conformance\V1\UnimplementedRequest;
use Connectrpc\Conformance\V1\UnimplementedResponse;
use Google\Protobuf\Any;
use Google\Protobuf\Internal\Message;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Context;
use Wargasipil\ConnectRpc\ErrorDetail;

/**
 * The conformance service, served by this package: it answers each call
 * the way the request's "response definition" asks.
 */
final class ConformanceHandler implements ConformanceServiceInterface
{
    public function unary(UnaryRequest $request, Context $ctx): UnaryResponse
    {
        return new UnaryResponse(['payload' => $this->unaryPayload($request, $request->getResponseDefinition(), $ctx)]);
    }

    public function idempotentUnary(IdempotentUnaryRequest $request, Context $ctx): IdempotentUnaryResponse
    {
        return new IdempotentUnaryResponse(['payload' => $this->unaryPayload($request, $request->getResponseDefinition(), $ctx)]);
    }

    public function unimplemented(UnimplementedRequest $request, Context $ctx): UnimplementedResponse
    {
        throw new ConnectException(Code::Unimplemented, 'connectrpc.conformance.v1.ConformanceService.Unimplemented is not implemented');
    }

    public function serverStream(ServerStreamRequest $request, Context $ctx): iterable
    {
        $definition = $request->getResponseDefinition();
        $info = self::requestInfo($request, $ctx);
        if ($definition !== null) {
            self::setMetadata($ctx, $definition->getResponseHeaders(), $definition->getResponseTrailers());
        }

        // Headers are set above, outside the generator, so they go out
        // before the first delay.
        return self::stream($definition, $info);
    }

    /**
     * @return \Generator<int, ServerStreamResponse|null>
     */
    private static function stream(?StreamResponseDefinition $definition, RequestInfo $info): \Generator
    {
        if ($definition === null) {
            return;
        }
        $data = iterator_to_array($definition->getResponseData());
        if ($data === []) {
            if ($definition->hasError()) {
                throw self::error($definition->getError(), $info);
            }

            return;
        }
        // Yielding null sends the response headers now.
        yield null;
        foreach ($data as $i => $bytes) {
            if ($definition->getResponseDelayMs() > 0) {
                usleep($definition->getResponseDelayMs() * 1000);
            }
            $payload = new ConformancePayload(['data' => $bytes]);
            if ($i === 0) {
                $payload->setRequestInfo($info);
            }
            yield new ServerStreamResponse(['payload' => $payload]);
        }
        if ($definition->hasError()) {
            throw self::error($definition->getError(), null);
        }
    }

    private function unaryPayload(UnaryRequest|IdempotentUnaryRequest $request, ?UnaryResponseDefinition $definition, Context $ctx): ConformancePayload
    {
        $info = self::requestInfo($request, $ctx);
        if ($definition === null) {
            return new ConformancePayload(['request_info' => $info]);
        }
        self::setMetadata($ctx, $definition->getResponseHeaders(), $definition->getResponseTrailers());
        if ($definition->getResponseDelayMs() > 0) {
            usleep($definition->getResponseDelayMs() * 1000);
        }
        if ($definition->hasError()) {
            throw self::error($definition->getError(), $info);
        }

        return new ConformancePayload(['data' => $definition->getResponseData(), 'request_info' => $info]);
    }

    private static function requestInfo(Message $request, Context $ctx): RequestInfo
    {
        $headers = [];
        foreach ($ctx->headers() as $name => $values) {
            $headers[] = new Header(['name' => $name, 'value' => $values]);
        }
        $any = new Any();
        $any->pack($request);
        $info = new RequestInfo(['request_headers' => $headers, 'requests' => [$any]]);
        if ($ctx->timeoutMs() !== null) {
            $info->setTimeoutMs($ctx->timeoutMs());
        }
        if ($ctx->request()->isMethod('GET')) {
            $info->setConnectGetInfo(new ConnectGetInfo(['query_params' => self::queryParams($ctx)]));
        }

        return $info;
    }

    /**
     * The query parameters as sent, without PHP's renaming of keys.
     *
     * @return list<Header>
     */
    private static function queryParams(Context $ctx): array
    {
        $params = [];
        $query = $ctx->request()->server->get('QUERY_STRING');
        foreach (explode('&', is_string($query) ? $query : '') as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $params[urldecode($name)][] = urldecode($value);
        }
        $headers = [];
        foreach ($params as $name => $values) {
            $headers[] = new Header(['name' => (string) $name, 'value' => $values]);
        }

        return $headers;
    }

    /**
     * @param iterable<Header> $headers
     * @param iterable<Header> $trailers
     */
    private static function setMetadata(Context $ctx, iterable $headers, iterable $trailers): void
    {
        foreach ($headers as $header) {
            $ctx->setResponseHeader($header->getName(), iterator_to_array($header->getValue(), false));
        }
        foreach ($trailers as $trailer) {
            $ctx->setResponseTrailer($trailer->getName(), iterator_to_array($trailer->getValue(), false));
        }
    }

    private static function error(?Error $error, ?RequestInfo $info): ConnectException
    {
        $details = [];
        foreach ($error?->getDetails() ?? [] as $any) {
            /** @var Any $any */
            $type = $any->getTypeUrl();
            $details[] = new ErrorDetail(substr($type, (int) strrpos($type, '/') + 1), $any->getValue());
        }
        if ($info !== null) {
            $details[] = ErrorDetail::fromMessage($info);
        }

        return new ConnectException(Code::fromGrpcCode($error?->getCode() ?? 2), $error?->getMessage() ?? '', $details);
    }
}
