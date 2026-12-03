<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Wire;

use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\ErrorDetail;

/**
 * The gRPC-Web error trailers: grpc-status, grpc-message and
 * grpc-status-details-bin (a google.rpc.Status message, encoded here by hand
 * so no extra protobuf package is needed).
 */
final class GrpcStatus
{
    /**
     * The trailers that describe an error, or success when $error is null.
     *
     * @return array<string, list<string>>
     */
    public static function trailers(?ConnectException $error): array
    {
        if ($error === null) {
            return ['grpc-status' => ['0']];
        }
        $trailers = [
            'grpc-status' => [(string) $error->code()->grpcCode()],
            'grpc-message' => [Headers::percentEncode($error->rawMessage())],
        ];
        if ($error->details() !== []) {
            $trailers['grpc-status-details-bin'] = [Headers::encodeBinary(self::encodeStatus($error))];
        }

        return $trailers;
    }

    /**
     * google.rpc.Status { int32 code = 1; string message = 2; repeated google.protobuf.Any details = 3; }
     */
    public static function encodeStatus(ConnectException $error): string
    {
        $out = ProtoWire::varintField(1, $error->code()->grpcCode());
        if ($error->rawMessage() !== '') {
            $out .= ProtoWire::bytesField(2, $error->rawMessage());
        }
        foreach ($error->details() as $detail) {
            $any = ProtoWire::bytesField(1, 'type.googleapis.com/'.$detail->type);
            if ($detail->value !== '') {
                $any .= ProtoWire::bytesField(2, $detail->value);
            }
            $out .= ProtoWire::bytesField(3, $any);
        }

        return $out;
    }

    /**
     * Reads the error from gRPC trailers (or the headers of a trailers-only
     * response). Returns null when grpc-status is 0.
     *
     * @param array<string, list<string>> $trailers lowercase names
     *
     * @throws ConnectException internal when grpc-status is missing or bad
     */
    public static function fromTrailers(array $trailers): ?ConnectException
    {
        $status = $trailers['grpc-status'][0] ?? null;
        if ($status === null || ! ctype_digit($status)) {
            throw new ConnectException(Code::Internal, 'protocol error: missing or invalid grpc-status');
        }
        if ($status === '0') {
            return null;
        }
        $code = Code::fromGrpcCode((int) $status);
        $message = Headers::percentDecode($trailers['grpc-message'][0] ?? '');
        $details = [];
        $bin = $trailers['grpc-status-details-bin'][0] ?? null;
        if ($bin !== null) {
            $decoded = Headers::decodeBinary($bin);
            if ($decoded !== null) {
                try {
                    foreach (ProtoWire::fields($decoded) as [$field, , $value]) {
                        if ($field === 2 && is_string($value)) {
                            $message = $value;
                        } elseif ($field === 3 && is_string($value)) {
                            $details[] = self::decodeAny($value);
                        }
                    }
                } catch (\UnexpectedValueException) {
                    // Keep code and message from the plain trailers.
                }
            }
        }
        $metadata = array_filter(
            $trailers,
            static fn (string $name): bool => ! Headers::isProtocolHeader($name),
            ARRAY_FILTER_USE_KEY,
        );

        return new ConnectException($code, $message, $details, $metadata);
    }

    private static function decodeAny(string $any): ErrorDetail
    {
        $url = '';
        $value = '';
        foreach (ProtoWire::fields($any) as [$field, , $data]) {
            if ($field === 1 && is_string($data)) {
                $url = $data;
            } elseif ($field === 2 && is_string($data)) {
                $value = $data;
            }
        }
        $slash = strrpos($url, '/');

        return new ErrorDetail($slash === false ? $url : substr($url, $slash + 1), $value);
    }
}
