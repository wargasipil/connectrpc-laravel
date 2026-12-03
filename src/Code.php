<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc;

/**
 * The 16 error codes of Connect and gRPC.
 *
 * The string value is the name used on the wire by the Connect protocol.
 * grpcCode() gives the number used by gRPC and gRPC-Web, and httpStatus()
 * the HTTP status of a unary Connect error response.
 */
enum Code: string
{
    case Canceled = 'canceled';
    case Unknown = 'unknown';
    case InvalidArgument = 'invalid_argument';
    case DeadlineExceeded = 'deadline_exceeded';
    case NotFound = 'not_found';
    case AlreadyExists = 'already_exists';
    case PermissionDenied = 'permission_denied';
    case ResourceExhausted = 'resource_exhausted';
    case FailedPrecondition = 'failed_precondition';
    case Aborted = 'aborted';
    case OutOfRange = 'out_of_range';
    case Unimplemented = 'unimplemented';
    case Internal = 'internal';
    case Unavailable = 'unavailable';
    case DataLoss = 'data_loss';
    case Unauthenticated = 'unauthenticated';

    /**
     * The gRPC status number (1 to 16). 0 means OK in gRPC and is not a Code.
     */
    public function grpcCode(): int
    {
        return match ($this) {
            self::Canceled => 1,
            self::Unknown => 2,
            self::InvalidArgument => 3,
            self::DeadlineExceeded => 4,
            self::NotFound => 5,
            self::AlreadyExists => 6,
            self::PermissionDenied => 7,
            self::ResourceExhausted => 8,
            self::FailedPrecondition => 9,
            self::Aborted => 10,
            self::OutOfRange => 11,
            self::Unimplemented => 12,
            self::Internal => 13,
            self::Unavailable => 14,
            self::DataLoss => 15,
            self::Unauthenticated => 16,
        };
    }

    /**
     * The Code for a gRPC status number. Numbers outside 1 to 16 give Unknown.
     */
    public static function fromGrpcCode(int $code): self
    {
        foreach (self::cases() as $case) {
            if ($case->grpcCode() === $code) {
                return $case;
            }
        }

        return self::Unknown;
    }

    /**
     * The HTTP status a unary Connect error response uses for this code.
     */
    public function httpStatus(): int
    {
        return match ($this) {
            self::Canceled => 499,
            self::Unknown => 500,
            self::InvalidArgument => 400,
            self::DeadlineExceeded => 504,
            self::NotFound => 404,
            self::AlreadyExists => 409,
            self::PermissionDenied => 403,
            self::ResourceExhausted => 429,
            self::FailedPrecondition => 400,
            self::Aborted => 409,
            self::OutOfRange => 400,
            self::Unimplemented => 501,
            self::Internal => 500,
            self::Unavailable => 503,
            self::DataLoss => 500,
            self::Unauthenticated => 401,
        };
    }

    /**
     * The Code for an HTTP status, following the table of the Connect
     * specification for responses that carry no Connect error: 400 is
     * internal, 401 unauthenticated, 403 permission_denied, 404
     * unimplemented, 429, 502, 503 and 504 unavailable, anything else unknown.
     */
    public static function fromHttpStatus(int $status): self
    {
        return match ($status) {
            400 => self::Internal,
            401 => self::Unauthenticated,
            403 => self::PermissionDenied,
            404 => self::Unimplemented,
            429, 502, 503, 504 => self::Unavailable,
            default => self::Unknown,
        };
    }
}
