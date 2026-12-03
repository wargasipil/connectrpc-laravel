<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Server;

use Illuminate\Http\Request;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\Codec\Codec;
use Wargasipil\ConnectRpc\Codec\Codecs;
use Wargasipil\ConnectRpc\Codec\JsonCodec;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Descriptor\MethodDescriptor;
use Wargasipil\ConnectRpc\Descriptor\StreamType;
use Wargasipil\ConnectRpc\Protocol;
use Wargasipil\ConnectRpc\Wire\Gzip;
use Wargasipil\ConnectRpc\Wire\Timeout;

/**
 * What the request's method, headers and query say about the call: the
 * protocol, codec, compression and timeout.
 *
 * Problems that can be reported in the protocol (a bad timeout, an unknown
 * compression) are kept in $error, so the caller still gets a proper RPC
 * error. Requests that fit no protocol throw UnsupportedRequest.
 *
 * @internal
 */
final class Negotiation
{
    /**
     * @param array<string, string> $query Query parameters of a Connect GET request.
     */
    public function __construct(
        public readonly Protocol $protocol,
        public readonly bool $streaming,
        public readonly bool $get,
        public readonly Codec $codec,
        public readonly string $contentType,
        public readonly bool $text = false,
        public readonly string $requestCompression = 'identity',
        public readonly string $responseCompression = 'identity',
        public readonly ?int $timeoutMs = null,
        public readonly ?ConnectException $error = null,
        public readonly array $query = [],
    ) {
    }

    /**
     * Names of the compressions this server can use.
     *
     * @return list<string>
     */
    public static function supportedCompressions(): array
    {
        return Gzip::available() ? ['gzip'] : [];
    }

    /**
     * @throws UnsupportedRequest
     */
    public static function fromRequest(Request $request, MethodDescriptor $method): self
    {
        $httpMethod = strtoupper($request->getMethod());
        if ($httpMethod === 'GET' || $httpMethod === 'HEAD') {
            return self::forGet($request, $method);
        }
        if ($httpMethod !== 'POST') {
            throw new UnsupportedRequest(405, ['Allow' => $method->allowsGet() ? 'GET, POST' : 'POST']);
        }

        $contentType = self::canonicalContentType((string) $request->headers->get('Content-Type', ''));
        $error = null;

        if (str_starts_with($contentType, 'application/grpc-web')) {
            [$codecName, $text] = match ($contentType) {
                'application/grpc-web', 'application/grpc-web+proto' => ['proto', false],
                'application/grpc-web+json' => ['json', false],
                'application/grpc-web-text', 'application/grpc-web-text+proto' => ['proto', true],
                'application/grpc-web-text+json' => ['json', true],
                default => throw self::unsupportedMediaType($method),
            };
            [$requestCompression, $responseCompression] = self::negotiateCompression(
                (string) $request->headers->get('Grpc-Encoding', ''),
                (string) $request->headers->get('Grpc-Accept-Encoding', ''),
                $error,
            );
            $timeoutMs = self::timeout(fn () => Timeout::parseGrpc($request->headers->get('Grpc-Timeout')), $error);

            return new self(
                protocol: Protocol::GrpcWeb,
                streaming: true,
                get: false,
                codec: Codecs::get($codecName) ?? new JsonCodec(),
                contentType: $contentType === 'application/grpc-web' ? 'application/grpc-web+proto' : $contentType,
                text: $text,
                requestCompression: $requestCompression,
                responseCompression: $responseCompression,
                timeoutMs: $timeoutMs,
                error: $error,
            );
        }

        if ($method->streamType === StreamType::Unary) {
            $codecName = match ($contentType) {
                'application/proto' => 'proto',
                'application/json', 'application/json; charset=utf-8' => 'json',
                default => throw self::unsupportedMediaType($method),
            };
            [$requestCompression, $responseCompression] = self::negotiateCompression(
                (string) $request->headers->get('Content-Encoding', ''),
                (string) $request->headers->get('Accept-Encoding', ''),
                $error,
            );
        } else {
            $codecName = match ($contentType) {
                'application/connect+proto' => 'proto',
                'application/connect+json', 'application/connect+json; charset=utf-8' => 'json',
                default => throw self::unsupportedMediaType($method),
            };
            [$requestCompression, $responseCompression] = self::negotiateCompression(
                (string) $request->headers->get('Connect-Content-Encoding', ''),
                (string) $request->headers->get('Connect-Accept-Encoding', ''),
                $error,
            );
        }
        $timeoutMs = self::timeout(fn () => Timeout::parseConnect($request->headers->get('Connect-Timeout-Ms')), $error);
        $version = $request->headers->get('Connect-Protocol-Version');
        if ($error === null && $version !== null && $version !== '1') {
            $error = new ConnectException(Code::InvalidArgument, sprintf('connect-protocol-version must be "1": got "%s"', $version));
        }

        return new self(
            protocol: Protocol::Connect,
            streaming: $method->streamType !== StreamType::Unary,
            get: false,
            codec: Codecs::get($codecName) ?? new JsonCodec(),
            contentType: $contentType,
            requestCompression: $requestCompression,
            responseCompression: $responseCompression,
            timeoutMs: $timeoutMs,
            error: $error,
        );
    }

    private static function forGet(Request $request, MethodDescriptor $method): self
    {
        if (! $method->allowsGet()) {
            throw new UnsupportedRequest(405, ['Allow' => 'POST']);
        }
        if ((int) $request->headers->get('Content-Length', '0') > 0) {
            throw new UnsupportedRequest(415);
        }
        $queryString = $request->server->get('QUERY_STRING');
        $query = self::parseQuery(is_string($queryString) ? $queryString : '');
        $error = null;
        $encoding = $query['encoding'] ?? null;
        $codec = $encoding === null ? new JsonCodec() : Codecs::get($encoding);
        if ($codec === null) {
            throw new UnsupportedRequest(415);
        }
        if ($encoding === null) {
            $error = new ConnectException(Code::InvalidArgument, 'missing encoding parameter');
        } elseif (! array_key_exists('message', $query)) {
            $error = new ConnectException(Code::InvalidArgument, 'missing message parameter');
        } elseif (array_key_exists('connect', $query) && $query['connect'] !== 'v1') {
            $error = new ConnectException(Code::InvalidArgument, sprintf('connect must be "v1": got "%s"', $query['connect']));
        }
        [$requestCompression, $responseCompression] = self::negotiateCompression(
            $query['compression'] ?? '',
            (string) $request->headers->get('Accept-Encoding', ''),
            $error,
        );
        $timeoutMs = self::timeout(fn () => Timeout::parseConnect($request->headers->get('Connect-Timeout-Ms')), $error);

        return new self(
            protocol: Protocol::Connect,
            streaming: false,
            get: true,
            codec: $codec,
            contentType: 'application/'.$codec->name(),
            requestCompression: $requestCompression,
            responseCompression: $responseCompression,
            timeoutMs: $timeoutMs,
            error: $error,
            query: $query,
        );
    }

    /**
     * Lowercases a Content-Type and normalises the spacing of its parameters.
     */
    public static function canonicalContentType(string $contentType): string
    {
        $parts = array_map('trim', explode(';', strtolower(trim($contentType))));
        $base = array_shift($parts);
        $params = array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
        $params = array_map(static fn (string $p): string => (string) preg_replace('/\s*=\s*/', '=', $p), $params);

        return $params === [] ? $base : $base.'; '.implode('; ', $params);
    }

    /**
     * Parses a raw query string. Values keep every byte: Laravel's input
     * middleware (TrimStrings, ConvertEmptyStringsToNull) never touches them.
     *
     * @return array<string, string>
     */
    public static function parseQuery(string $query): array
    {
        $params = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            $name = urldecode($parts[0]);
            if (! array_key_exists($name, $params)) {
                $params[$name] = urldecode($parts[1] ?? '');
            }
        }

        return $params;
    }

    /**
     * @return array{0: string, 1: string} request and response compression
     */
    private static function negotiateCompression(string $sent, string $accept, ?ConnectException &$error): array
    {
        $supported = self::supportedCompressions();
        $sent = strtolower(trim($sent));
        $requestCompression = 'identity';
        if ($sent !== '' && $sent !== 'identity') {
            if (in_array($sent, $supported, true)) {
                $requestCompression = $sent;
            } elseif ($error === null) {
                $error = new ConnectException(Code::Unimplemented, sprintf(
                    'unknown compression "%s": supported encodings are %s',
                    $sent,
                    $supported === [] ? 'identity' : implode(',', $supported),
                ));
            }
        }
        $responseCompression = $requestCompression;
        if ($responseCompression === 'identity' && $accept !== '') {
            foreach (preg_split('/[\s,]+/', strtolower($accept)) ?: [] as $name) {
                $name = trim(explode(';', $name)[0]);
                if (in_array($name, $supported, true)) {
                    $responseCompression = $name;
                    break;
                }
            }
        }

        return [$requestCompression, $responseCompression];
    }

    /**
     * @param \Closure(): ?int $parse
     */
    private static function timeout(\Closure $parse, ?ConnectException &$error): ?int
    {
        try {
            return $parse();
        } catch (ConnectException $e) {
            $error ??= $e;

            return null;
        }
    }

    private static function unsupportedMediaType(MethodDescriptor $method): UnsupportedRequest
    {
        $connect = $method->streamType === StreamType::Unary
            ? 'application/proto, application/json'
            : 'application/connect+proto, application/connect+json';

        return new UnsupportedRequest(415, [
            'Accept-Post' => $connect.', application/grpc-web, application/grpc-web+proto, application/grpc-web+json, '
                .'application/grpc-web-text, application/grpc-web-text+proto, application/grpc-web-text+json',
        ]);
    }

    /**
     * The response header that names the compression of response messages.
     */
    public function compressionHeader(): string
    {
        return match (true) {
            $this->protocol === Protocol::GrpcWeb => 'grpc-encoding',
            $this->streaming => 'connect-content-encoding',
            default => 'content-encoding',
        };
    }

    /**
     * The response header that lists the compressions the server accepts.
     */
    public function acceptCompressionHeader(): string
    {
        return match (true) {
            $this->protocol === Protocol::GrpcWeb => 'grpc-accept-encoding',
            $this->streaming => 'connect-accept-encoding',
            default => 'accept-encoding',
        };
    }
}
