<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Plugin;

use Google\Protobuf\Internal\FileDescriptorProto;

/**
 * PHP names exactly as Google's official PHP generator (protoc --php_out)
 * makes them, so generated service files sit next to the message classes:
 * package to namespace, the php_namespace and php_class_prefix options,
 * and the "PB" prefix for names that are PHP reserved words.
 *
 * Ported from protobuf's src/google/protobuf/compiler/php/names.cc and
 * php_generator.cc.
 */
final class Names
{
    /** Names the PHP generator prefixes (compared lowercase). */
    private const RESERVED = [
        'abstract', 'and', 'array', 'as', 'bool',
        'break', 'callable', 'case', 'catch', 'class',
        'clone', 'const', 'continue', 'declare', 'default',
        'die', 'do', 'echo', 'else', 'elseif',
        'empty', 'enddeclare', 'endfor', 'endforeach', 'endif',
        'endswitch', 'endwhile', 'eval', 'exit', 'extends',
        'false', 'final', 'finally', 'float', 'fn',
        'for', 'foreach', 'function', 'global', 'goto',
        'if', 'implements', 'include', 'include_once', 'instanceof',
        'insteadof', 'int', 'interface', 'isset', 'iterable',
        'list', 'match', 'mixed', 'namespace', 'never',
        'new', 'null', 'object', 'or', 'parent',
        'print', 'private', 'protected', 'public', 'readonly',
        'require', 'require_once', 'return', 'self', 'static',
        'string', 'switch', 'throw', 'trait', 'true',
        'try', 'unset', 'use', 'var', 'void',
        'while', 'xor', 'yield',
    ];

    /** Characters the PHP generator refuses in namespace options (they could inject code). */
    private const BANNED_NAMESPACE_CHARS = ";{}()'\"`\$#=<>|&[]/\n\r!?*~^%@,\0";

    public static function isReserved(string $name): bool
    {
        return in_array(strtolower($name), self::RESERVED, true);
    }

    /**
     * "GPB" or "PB" for a reserved class name, else "".
     */
    public static function reservedPrefix(string $classname, FileDescriptorProto $file): string
    {
        if (! self::isReserved($classname)) {
            return '';
        }

        return $file->getPackage() === 'google.protobuf' ? 'GPB' : 'PB';
    }

    /**
     * The file's php_class_prefix, or the reserved-word prefix.
     */
    public static function classNamePrefix(string $classname, FileDescriptorProto $file): string
    {
        $options = $file->getOptions();
        $prefix = $options !== null ? (string) $options->getPhpClassPrefix() : '';

        return $prefix !== '' ? $prefix : self::reservedPrefix($classname, $file);
    }

    /**
     * The namespace of the file's classes, without leading or trailing
     * backslash ("" for none).
     *
     * @throws \InvalidArgumentException for a php_namespace with forbidden characters
     */
    public static function rootNamespace(FileDescriptorProto $file): string
    {
        if ($file->getName() === 'google/protobuf/descriptor.proto') {
            return 'Google\\Protobuf\\Internal';
        }
        $options = $file->getOptions();
        if ($options !== null && $options->hasPhpNamespace()) {
            $namespace = (string) $options->getPhpNamespace();
            self::assertValidNamespace($namespace);

            return $namespace;
        }

        return $file->getPackage() === '' ? '' : self::phpName($file->getPackage());
    }

    /**
     * A dotted package as a namespace: "greet.v1" becomes "Greet\V1",
     * "foo.list" becomes "Foo\PBList".
     */
    public static function phpName(string $fullName): string
    {
        $segment = '';
        $result = '';
        $capNext = true;
        $length = strlen($fullName);
        for ($i = 0; $i < $length; $i++) {
            $c = $fullName[$i];
            if ($c >= 'a' && $c <= 'z' && $capNext) {
                $segment .= strtoupper($c);
                $capNext = false;
            } elseif ($c === '.') {
                $result .= (self::isReserved($segment) ? 'PB' : '').$segment.'\\';
                $segment = '';
                $capNext = true;
            } else {
                $segment .= $c;
                $capNext = false;
            }
        }

        return $result.(self::isReserved($segment) ? 'PB' : '').$segment;
    }

    /**
     * The class name of a message (or enum) inside the file's namespace:
     * nested types become "Outer\Inner".
     *
     * @param list<string> $path the type's name and the names of the messages around it, outermost first
     */
    public static function nestedClassName(array $path, FileDescriptorProto $file): string
    {
        $parts = [];
        foreach ($path as $name) {
            $parts[] = self::classNamePrefix($name, $file).$name;
        }

        return implode('\\', $parts);
    }

    /**
     * The fully-qualified class name of a message, without leading backslash.
     *
     * @param list<string> $path
     */
    public static function messageClass(array $path, FileDescriptorProto $file): string
    {
        return self::qualify(self::rootNamespace($file), self::nestedClassName($path, $file));
    }

    /**
     * The fully-qualified base name for a service's classes, such as
     * "Greet\V1\GreetService" (the generated classes add Interface, Client
     * and Descriptor).
     */
    public static function serviceClass(string $service, FileDescriptorProto $file): string
    {
        return self::qualify(self::rootNamespace($file), self::classNamePrefix($service, $file).$service);
    }

    /**
     * protobuf's UnderscoresToCamelCase: "get_user" becomes "getUser"
     * (or "GetUser" with $capFirst), "GetUser" becomes "getUser".
     */
    public static function camelCase(string $name, bool $capFirst): string
    {
        $result = '';
        $length = strlen($name);
        for ($i = 0; $i < $length; $i++) {
            $c = $name[$i];
            if ($c >= 'a' && $c <= 'z') {
                $result .= $capFirst ? strtoupper($c) : $c;
                $capFirst = false;
            } elseif ($c >= 'A' && $c <= 'Z') {
                $result .= ($i === 0 && ! $capFirst) ? strtolower($c) : $c;
                $capFirst = false;
            } elseif ($c >= '0' && $c <= '9') {
                $result .= $c;
                $capFirst = true;
            } else {
                $capFirst = true;
            }
        }
        if ($length > 0 && $name[$length - 1] === '#') {
            $result .= '_';
        }

        return $result;
    }

    /**
     * The path of a class's file under the output directory:
     * "Greet\V1\GreetServiceClient" becomes "Greet/V1/GreetServiceClient.php".
     */
    public static function classFile(string $class): string
    {
        return str_replace('\\', '/', $class).'.php';
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function assertValidNamespace(string $namespace): void
    {
        $bad = strpbrk($namespace, self::BANNED_NAMESPACE_CHARS);
        if ($bad !== false) {
            throw new \InvalidArgumentException(sprintf(
                "Invalid character in PHP namespace option: character '%s' is not allowed because it could enable code injection.",
                $bad[0],
            ));
        }
    }

    private static function qualify(string $namespace, string $class): string
    {
        return $namespace === '' ? $class : $namespace.'\\'.$class;
    }
}
