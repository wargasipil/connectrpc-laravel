<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Wire;

use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;

/**
 * gzip compression, when PHP has the zlib extension.
 *
 * Decompression stops as soon as the output passes the limit, so a small
 * "gzip bomb" cannot fill the memory.
 */
final class Gzip
{
    /** Input is inflated in pieces of this size, so one piece can grow to about 1 MiB at most. */
    private const PIECE = 1024;

    public static function available(): bool
    {
        return function_exists('gzencode') && function_exists('inflate_init') && function_exists('inflate_add');
    }

    public static function compress(string $data): string
    {
        $out = gzencode($data);
        if ($out === false) {
            throw new ConnectException(Code::Internal, 'gzip: compress failed');
        }

        return $out;
    }

    /**
     * @param int $maxBytes Largest decompressed size allowed, 0 for no limit.
     *
     * @throws ConnectException invalid_argument for data that is not gzip,
     *                          resource_exhausted when the output would pass $maxBytes
     */
    public static function decompress(string $data, int $maxBytes = 0): string
    {
        if ($data === '') {
            return '';
        }
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) {
            throw new ConnectException(Code::Internal, 'gzip: cannot start decompression');
        }
        $out = '';
        $length = strlen($data);
        for ($offset = 0; $offset < $length; $offset += self::PIECE) {
            $last = $offset + self::PIECE >= $length;
            $piece = @inflate_add($context, substr($data, $offset, self::PIECE), $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
            if ($piece === false) {
                throw new ConnectException(Code::InvalidArgument, 'gzip: invalid compressed data');
            }
            $out .= $piece;
            if ($maxBytes > 0 && strlen($out) > $maxBytes) {
                throw new ConnectException(Code::ResourceExhausted, sprintf(
                    'decompressed message is larger than configured max %d',
                    $maxBytes,
                ));
            }
            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                break;
            }
        }
        if (inflate_get_status($context) !== ZLIB_STREAM_END) {
            throw new ConnectException(Code::InvalidArgument, 'gzip: compressed data is cut off');
        }

        return $out;
    }
}
