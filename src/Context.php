<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc;

use Illuminate\Http\Request;
use Wargasipil\ConnectRpc\Descriptor\MethodDescriptor;
use Wargasipil\ConnectRpc\Wire\Headers;

/**
 * What a handler method knows about its call, next to the request message:
 * the HTTP request, the user, request headers, the deadline, and the
 * response headers and trailers it wants to send.
 */
final class Context
{
    /** @var array<string, list<string>> */
    private array $responseHeaders = [];

    /** @var array<string, list<string>> */
    private array $responseTrailers = [];

    private bool $headersSent = false;

    /**
     * @param float|null $deadline  Unix time (seconds, with microseconds) by which the call must end, or null.
     * @param int|null   $timeoutMs The timeout the client sent, in milliseconds, or null.
     */
    public function __construct(
        private readonly Request $request,
        private readonly MethodDescriptor $method,
        private readonly Protocol $protocol,
        private readonly string $codec,
        private readonly ?float $deadline = null,
        private readonly ?int $timeoutMs = null,
    ) {
    }

    /**
     * The Laravel request. Its body is the encoded message: read the message
     * from the handler's first argument instead.
     */
    public function request(): Request
    {
        return $this->request;
    }

    /**
     * The authenticated user, as `$request->user($guard)`.
     */
    public function user(?string $guard = null): mixed
    {
        return $this->request->user($guard);
    }

    public function method(): MethodDescriptor
    {
        return $this->method;
    }

    public function protocol(): Protocol
    {
        return $this->protocol;
    }

    /**
     * The codec of the call: "proto" or "json".
     */
    public function codec(): string
    {
        return $this->codec;
    }

    /**
     * The first value of a request header, or null.
     */
    public function header(string $name): ?string
    {
        return $this->headerValues($name)[0] ?? null;
    }

    /**
     * Every value of a request header.
     *
     * @return list<string>
     */
    public function headerValues(string $name): array
    {
        $values = $this->request->headers->all(strtolower($name));

        return array_values(array_filter($values, 'is_string'));
    }

    /**
     * All request headers, lowercase names to values.
     *
     * @return array<string, list<string>>
     */
    public function headers(): array
    {
        $headers = [];
        foreach ($this->request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = array_values(array_filter((array) $values, 'is_string'));
        }

        return $headers;
    }

    /**
     * The decoded value of a binary ("-bin") request header, or null when it
     * is absent or not valid base64.
     */
    public function binaryHeader(string $name): ?string
    {
        $value = $this->header($name);

        return $value === null ? null : Headers::decodeBinary($value);
    }

    /**
     * The timeout the client sent, in milliseconds, or null for none.
     */
    public function timeoutMs(): ?int
    {
        return $this->timeoutMs;
    }

    /**
     * Unix time (seconds, with microseconds) by which the call must end, or null.
     */
    public function deadline(): ?float
    {
        return $this->deadline;
    }

    /**
     * Milliseconds left before the deadline (0 when it has passed), or null.
     *
     * @phpstan-impure
     */
    public function remainingMs(): ?int
    {
        if ($this->deadline === null) {
            return null;
        }

        return max(0, (int) floor(($this->deadline - microtime(true)) * 1000));
    }

    /**
     * Whether the deadline has passed. Long handlers can check it and stop
     * early; the server also checks it when the handler returns and before
     * each streamed message.
     *
     * @phpstan-impure
     */
    public function deadlineExceeded(): bool
    {
        return $this->deadline !== null && microtime(true) >= $this->deadline;
    }

    /**
     * Sets a response header, replacing earlier values. For a "-bin" name,
     * pass raw bytes: they are base64-encoded for you. For server streams,
     * set headers before the first message is yielded.
     *
     * @param string|list<string> $value
     */
    public function setResponseHeader(string $name, string|array $value): void
    {
        $this->responseHeaders[strtolower($name)] = $this->encodeValues($name, (array) $value);
    }

    /**
     * Adds a value to a response header.
     */
    public function addResponseHeader(string $name, string $value): void
    {
        $this->responseHeaders[strtolower($name)][] = $this->encodeValues($name, [$value])[0];
    }

    /**
     * Response headers set so far (base64 already applied to "-bin" names).
     *
     * @return array<string, list<string>>
     */
    public function responseHeaders(): array
    {
        return $this->responseHeaders;
    }

    /**
     * Sets a response trailer, replacing earlier values. Trailers are sent
     * after the response message(s).
     *
     * @param string|list<string> $value
     */
    public function setResponseTrailer(string $name, string|array $value): void
    {
        $this->responseTrailers[strtolower($name)] = $this->encodeValues($name, (array) $value);
    }

    /**
     * Adds a value to a response trailer.
     */
    public function addResponseTrailer(string $name, string $value): void
    {
        $this->responseTrailers[strtolower($name)][] = $this->encodeValues($name, [$value])[0];
    }

    /**
     * Response trailers set so far.
     *
     * @return array<string, list<string>>
     */
    public function responseTrailers(): array
    {
        return $this->responseTrailers;
    }

    /**
     * Whether the response headers have been sent (server streams, after the
     * first message). Headers set after that are ignored.
     */
    public function headersSent(): bool
    {
        return $this->headersSent;
    }

    /**
     * @internal called by the server when a stream starts
     */
    public function markHeadersSent(): void
    {
        $this->headersSent = true;
    }

    /**
     * @param array<array-key, string> $values
     *
     * @return list<string>
     */
    private function encodeValues(string $name, array $values): array
    {
        $values = array_values(array_map('strval', $values));

        return Headers::isBinary($name) ? array_map([Headers::class, 'encodeBinary'], $values) : $values;
    }
}
