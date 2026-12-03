<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Wire;

/**
 * Helpers for metadata: binary ("-bin") values and gRPC's percent-encoding.
 */
final class Headers
{
    /**
     * Headers that belong to the protocols and the HTTP layer. They are not
     * copied from a response's error metadata, and a client does not report
     * them as trailers.
     */
    private const PROTOCOL = [
        'content-type', 'content-length', 'content-encoding', 'accept-encoding', 'host', 'user-agent',
        'connection', 'transfer-encoding', 'te', 'trailer', 'date',
        'connect-protocol-version', 'connect-timeout-ms', 'connect-content-encoding', 'connect-accept-encoding',
        'grpc-status', 'grpc-message', 'grpc-status-details-bin', 'grpc-encoding', 'grpc-accept-encoding',
        'grpc-timeout', 'grpc-message-type',
    ];

    public static function isProtocolHeader(string $name): bool
    {
        return in_array(strtolower($name), self::PROTOCOL, true);
    }

    /**
     * Whether a metadata name carries binary values (ends in "-bin").
     */
    public static function isBinary(string $name): bool
    {
        return str_ends_with(strtolower($name), '-bin');
    }

    /**
     * Makes a value safe for an HTTP header line: CR, LF and NUL become
     * spaces, as Go's net/http does. Use a "-bin" header for arbitrary bytes.
     */
    public static function sanitizeValue(string $value): string
    {
        return strtr($value, "\r\n\0", '   ');
    }

    /**
     * Drops names that are not valid HTTP tokens and sanitizes values.
     *
     * @param array<string, list<string>> $headers
     *
     * @return array<string, list<string>>
     */
    public static function sanitize(array $headers): array
    {
        $clean = [];
        foreach ($headers as $name => $values) {
            if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $name) !== 1) {
                continue;
            }
            $clean[$name] = array_map([self::class, 'sanitizeValue'], $values);
        }

        return $clean;
    }

    /**
     * Base64 for a binary header value: standard alphabet, no padding.
     */
    public static function encodeBinary(string $bytes): string
    {
        return rtrim(base64_encode($bytes), '=');
    }

    /**
     * Decodes a binary header value, padded or not. Returns null for
     * something that is not base64.
     */
    public static function decodeBinary(string $value): ?string
    {
        $value = trim($value);
        $value = str_pad($value, (int) (ceil(strlen($value) / 4) * 4), '=');
        $decoded = base64_decode($value, true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * Percent-encodes a grpc-message value: every byte outside printable
     * ASCII, and "%" itself.
     */
    public static function percentEncode(string $message): string
    {
        return (string) preg_replace_callback(
            '/[^\x20-\x24\x26-\x7e]/',
            static fn (array $m): string => sprintf('%%%02X', ord($m[0])),
            $message,
        );
    }

    public static function percentDecode(string $message): string
    {
        return rawurldecode($message);
    }

    /**
     * Parses a gRPC-Web trailers frame: HTTP/1 style "name: value" lines.
     *
     * @return array<string, list<string>> lowercase names
     */
    public static function parseTrailerBlock(string $block): array
    {
        $trailers = [];
        foreach (preg_split('/\r?\n/', $block) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $trailers[$name][] = trim(substr($line, $colon + 1));
        }

        return $trailers;
    }

    /**
     * Writes trailers as a gRPC-Web trailers frame body.
     *
     * @param array<string, list<string>> $trailers
     */
    public static function formatTrailerBlock(array $trailers): string
    {
        $block = '';
        foreach ($trailers as $name => $values) {
            foreach ($values as $value) {
                $block .= strtolower($name).': '.$value."\r\n";
            }
        }

        return $block;
    }
}
