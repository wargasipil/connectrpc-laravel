<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Wire;

use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\ErrorDetail;

/**
 * The JSON form of a Connect error, used as the body of a unary error and
 * inside the end-of-stream message:
 * {"code": "not_found", "message": "...", "details": [{"type": "...", "value": "<base64>"}]}
 */
final class ConnectErrorJson
{
    /**
     * @return array{code: string, message?: string, details?: list<array{type: string, value: string}>}
     */
    public static function toArray(ConnectException $error): array
    {
        $json = ['code' => $error->code()->value];
        if ($error->rawMessage() !== '') {
            $json['message'] = $error->rawMessage();
        }
        foreach ($error->details() as $detail) {
            $json['details'][] = [
                'type' => $detail->type,
                'value' => rtrim(base64_encode($detail->value), '='),
            ];
        }

        return $json;
    }

    public static function encode(ConnectException $error): string
    {
        return self::json(self::toArray($error));
    }

    /**
     * Encodes JSON the way the protocol wants it: no escaped slashes, and
     * invalid UTF-8 replaced instead of failing.
     */
    public static function json(mixed $value): string
    {
        return (string) json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }

    /**
     * Reads an error from its decoded JSON. Returns null when the value is
     * not a Connect error (no "code" string).
     *
     * @param array<string, list<string>> $metadata
     */
    public static function fromArray(mixed $json, array $metadata = []): ?ConnectException
    {
        if (! is_array($json) || ! is_string($json['code'] ?? null)) {
            return null;
        }
        $code = Code::tryFrom($json['code']) ?? Code::Unknown;
        $message = is_string($json['message'] ?? null) ? $json['message'] : '';
        $details = [];
        $list = $json['details'] ?? [];
        foreach (is_array($list) ? $list : [] as $detail) {
            if (! is_array($detail) || ! is_string($detail['type'] ?? null) || ! is_string($detail['value'] ?? null)) {
                continue;
            }
            $value = Headers::decodeBinary($detail['value']);
            if ($value === null) {
                continue;
            }
            $details[] = new ErrorDetail($detail['type'], $value, $detail['debug'] ?? null);
        }

        return new ConnectException($code, $message, $details, $metadata);
    }
}
