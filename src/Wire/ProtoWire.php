<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Wire;

/**
 * A small reader and writer for the protobuf binary format, for the few
 * messages this package encodes by hand (google.rpc.Status for gRPC-Web
 * errors, the protoc plugin request and response).
 */
final class ProtoWire
{
    public const VARINT = 0;
    public const FIXED64 = 1;
    public const BYTES = 2;
    public const FIXED32 = 5;

    public static function varint(int $value): string
    {
        $out = '';
        // Negative numbers become 10 bytes (two's complement), as in protobuf.
        for ($i = 0; $i < 10; $i++) {
            $byte = $value & 0x7F;
            $value = ($value >> 7) & (PHP_INT_MAX >> 6);
            if ($value === 0) {
                return $out.chr($byte);
            }
            $out .= chr($byte | 0x80);
        }

        return $out;
    }

    public static function tag(int $field, int $wireType): string
    {
        return self::varint(($field << 3) | $wireType);
    }

    public static function bytesField(int $field, string $bytes): string
    {
        return self::tag($field, self::BYTES).self::varint(strlen($bytes)).$bytes;
    }

    public static function varintField(int $field, int $value): string
    {
        return self::tag($field, self::VARINT).self::varint($value);
    }

    /**
     * Reads every field of a message.
     *
     * @return list<array{0: int, 1: int, 2: int|string}> field number, wire type, value
     *
     * @throws \UnexpectedValueException for malformed data
     */
    public static function fields(string $data): array
    {
        $fields = [];
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $key = self::readVarint($data, $offset);
            $field = $key >> 3;
            $type = $key & 7;
            if ($field === 0) {
                throw new \UnexpectedValueException('protobuf: field number 0');
            }
            switch ($type) {
                case self::VARINT:
                    $fields[] = [$field, $type, self::readVarint($data, $offset)];
                    break;
                case self::FIXED64:
                    $fields[] = [$field, $type, self::take($data, $offset, 8)];
                    break;
                case self::BYTES:
                    $size = self::readVarint($data, $offset);
                    $fields[] = [$field, $type, self::take($data, $offset, $size)];
                    break;
                case self::FIXED32:
                    $fields[] = [$field, $type, self::take($data, $offset, 4)];
                    break;
                default:
                    throw new \UnexpectedValueException('protobuf: unsupported wire type '.$type);
            }
        }

        return $fields;
    }

    private static function readVarint(string $data, int &$offset): int
    {
        $result = 0;
        $shift = 0;
        $length = strlen($data);
        while (true) {
            if ($offset >= $length || $shift > 63) {
                throw new \UnexpectedValueException('protobuf: truncated varint');
            }
            $byte = ord($data[$offset++]);
            $result |= ($byte & 0x7F) << $shift;
            if (($byte & 0x80) === 0) {
                return $result;
            }
            $shift += 7;
        }
    }

    private static function take(string $data, int &$offset, int $size): string
    {
        if ($size < 0 || $offset + $size > strlen($data)) {
            throw new \UnexpectedValueException('protobuf: truncated field');
        }
        $bytes = substr($data, $offset, $size);
        $offset += $size;

        return $bytes;
    }
}
