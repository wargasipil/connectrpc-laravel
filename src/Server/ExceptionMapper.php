<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Server;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;

/**
 * Turns any exception into a ConnectException.
 *
 * ConnectException passes through. Laravel's own exceptions get the code
 * that matches them. Anything else is "internal", and its message is only
 * sent when debug is on, so stack details never reach clients in production.
 */
final class ExceptionMapper
{
    public function __construct(private readonly bool $debug = false)
    {
    }

    public function map(\Throwable $e): ConnectException
    {
        if ($e instanceof ConnectException) {
            return $e;
        }
        if ($e instanceof ValidationException) {
            return new ConnectException(Code::InvalidArgument, self::validationMessage($e), previous: $e);
        }
        if ($e instanceof AuthenticationException) {
            return new ConnectException(Code::Unauthenticated, $e->getMessage() !== '' ? $e->getMessage() : 'Unauthenticated.', previous: $e);
        }
        if ($e instanceof AuthorizationException) {
            // Policies can deny "as not found" (status 404) to hide that a record exists.
            $code = $e->hasStatus() && $e->status() === 404 ? Code::NotFound : Code::PermissionDenied;

            return new ConnectException($code, $e->getMessage() !== '' ? $e->getMessage() : 'This action is unauthorized.', previous: $e);
        }
        if ($e instanceof RecordsNotFoundException) {
            return new ConnectException(Code::NotFound, $e->getMessage() !== '' ? $e->getMessage() : 'Not found.', previous: $e);
        }
        if ($e instanceof ThrottleRequestsException) {
            return new ConnectException(
                Code::ResourceExhausted,
                $e->getMessage() !== '' ? $e->getMessage() : 'Too Many Attempts.',
                metadata: self::metadataFromHeaders($e->getHeaders()),
                previous: $e,
            );
        }
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $message = $e->getMessage() !== '' ? $e->getMessage() : (Response::$statusTexts[$status] ?? 'HTTP '.$status);

            return new ConnectException(
                Code::fromHttpStatus($status),
                $message,
                metadata: self::metadataFromHeaders($e->getHeaders()),
                previous: $e,
            );
        }
        if ($e instanceof HttpResponseException) {
            $status = $e->getResponse()->getStatusCode();

            return new ConnectException(Code::fromHttpStatus($status), Response::$statusTexts[$status] ?? 'HTTP '.$status, previous: $e);
        }

        return new ConnectException(
            Code::Internal,
            $this->debug ? get_class($e).': '.$e->getMessage() : 'internal error',
            previous: $e,
        );
    }

    /**
     * Whether an exception should go to Laravel's exception reporting (the
     * log). Errors a handler throws on purpose and Laravel's client errors
     * are not reported.
     */
    public static function shouldReport(\Throwable $e): bool
    {
        return ! $e instanceof ConnectException
            && ! $e instanceof ValidationException
            && ! $e instanceof AuthenticationException
            && ! $e instanceof AuthorizationException
            && ! $e instanceof RecordsNotFoundException
            && ! $e instanceof HttpExceptionInterface
            && ! $e instanceof HttpResponseException;
    }

    /**
     * "field: message; field: message" from a ValidationException.
     */
    private static function validationMessage(ValidationException $e): string
    {
        $parts = [];
        foreach ($e->errors() as $field => $messages) {
            foreach ((array) $messages as $message) {
                $parts[] = $field.': '.$message;
            }
        }

        return $parts === [] ? $e->getMessage() : implode('; ', $parts);
    }

    /**
     * @param array<array-key, mixed> $headers
     *
     * @return array<string, list<string>>
     */
    private static function metadataFromHeaders(array $headers): array
    {
        $metadata = [];
        foreach ($headers as $name => $value) {
            foreach ((array) $value as $v) {
                if (is_scalar($v)) {
                    $metadata[strtolower((string) $name)][] = (string) $v;
                }
            }
        }

        return $metadata;
    }
}
