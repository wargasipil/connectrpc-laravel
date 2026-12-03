<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Codec;

/**
 * Finds a codec by its wire name.
 */
final class Codecs
{
    public static function get(string $name): ?Codec
    {
        return match (strtolower($name)) {
            'proto' => new ProtoCodec(),
            'json', 'json; charset=utf-8' => new JsonCodec(),
            default => null,
        };
    }
}
