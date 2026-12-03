<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Plugin;

use Wargasipil\ConnectRpc\Wire\ProtoWire;

/**
 * protoc's google.protobuf.compiler.CodeGeneratorResponse, encoded by hand.
 */
final class CodeGeneratorResponse
{
    /** CodeGeneratorResponse.Feature.FEATURE_PROTO3_OPTIONAL */
    public const FEATURE_PROTO3_OPTIONAL = 1;

    /** CodeGeneratorResponse.Feature.FEATURE_SUPPORTS_EDITIONS */
    public const FEATURE_SUPPORTS_EDITIONS = 2;

    /** google.protobuf.Edition values */
    public const EDITION_PROTO2 = 998;
    public const EDITION_2024 = 1001;

    /**
     * @param array<string, string> $files file name (relative to the output directory) to content
     */
    public function __construct(
        public readonly array $files = [],
        public readonly ?string $error = null,
    ) {
    }

    public function encode(): string
    {
        $out = '';
        if ($this->error !== null) {
            $out .= ProtoWire::bytesField(1, $this->error);
        }
        $out .= ProtoWire::varintField(2, self::FEATURE_PROTO3_OPTIONAL | self::FEATURE_SUPPORTS_EDITIONS);
        $out .= ProtoWire::varintField(3, self::EDITION_PROTO2);
        $out .= ProtoWire::varintField(4, self::EDITION_2024);
        foreach ($this->files as $name => $content) {
            $file = ProtoWire::bytesField(1, $name).ProtoWire::bytesField(15, $content);
            $out .= ProtoWire::bytesField(15, $file);
        }

        return $out;
    }

    /**
     * Reads a response back (for tests).
     */
    public static function decode(string $bytes): self
    {
        $files = [];
        $error = null;
        foreach (ProtoWire::fields($bytes) as [$field, , $value]) {
            if ($field === 1 && is_string($value)) {
                $error = $value;
            } elseif ($field === 15 && is_string($value)) {
                $name = '';
                $content = '';
                foreach (ProtoWire::fields($value) as [$f, , $v]) {
                    if ($f === 1 && is_string($v)) {
                        $name = $v;
                    } elseif ($f === 15 && is_string($v)) {
                        $content = $v;
                    }
                }
                $files[$name] = $content;
            }
        }

        return new self($files, $error);
    }
}
