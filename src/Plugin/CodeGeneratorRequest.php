<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Plugin;

use Google\Protobuf\Internal\FileDescriptorProto;
use Wargasipil\ConnectRpc\Wire\ProtoWire;

/**
 * protoc's google.protobuf.compiler.CodeGeneratorRequest, decoded by hand.
 *
 * google/protobuf for PHP ships the descriptor classes
 * (Google\Protobuf\Internal\FileDescriptorProto, ...) but not the plugin
 * messages, so only the outer message is read here; each proto_file is
 * handed to FileDescriptorProto. This needs no PHP extension.
 */
final class CodeGeneratorRequest
{
    /**
     * @param list<string>              $filesToGenerate .proto files named on the command line
     * @param list<FileDescriptorProto> $protoFiles      those files and everything they import, imports first
     */
    public function __construct(
        public readonly array $filesToGenerate,
        public readonly string $parameter,
        public readonly array $protoFiles,
    ) {
    }

    /**
     * @throws \UnexpectedValueException for malformed input
     */
    public static function decode(string $bytes): self
    {
        $files = [];
        $parameter = '';
        $protoFiles = [];
        foreach (ProtoWire::fields($bytes) as [$field, $type, $value]) {
            if ($type !== ProtoWire::BYTES || ! is_string($value)) {
                continue;
            }
            switch ($field) {
                case 1: // file_to_generate
                    $files[] = $value;
                    break;
                case 2: // parameter
                    $parameter = $value;
                    break;
                case 15: // proto_file
                    $file = new FileDescriptorProto();
                    try {
                        $file->mergeFromString($value);
                    } catch (\Throwable $e) {
                        throw new \UnexpectedValueException('cannot decode a FileDescriptorProto: '.$e->getMessage(), 0, $e);
                    }
                    $protoFiles[] = $file;
                    break;
            }
        }

        return new self($files, $parameter, $protoFiles);
    }

    /**
     * Encodes a request (used by tests to feed the generator).
     */
    public function encode(): string
    {
        $out = '';
        foreach ($this->filesToGenerate as $file) {
            $out .= ProtoWire::bytesField(1, $file);
        }
        if ($this->parameter !== '') {
            $out .= ProtoWire::bytesField(2, $this->parameter);
        }
        foreach ($this->protoFiles as $file) {
            $out .= ProtoWire::bytesField(15, $file->serializeToString());
        }

        return $out;
    }
}
