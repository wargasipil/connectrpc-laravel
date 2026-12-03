<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Plugin;

use Google\Protobuf\Internal\FileDescriptorProto;
use Google\Protobuf\Internal\FileDescriptorSet;
use PHPUnit\Framework\TestCase;
use Wargasipil\ConnectRpc\Plugin\CodeGeneratorRequest;
use Wargasipil\ConnectRpc\Plugin\CodeGeneratorResponse;
use Wargasipil\ConnectRpc\Plugin\Names;
use Wargasipil\ConnectRpc\Plugin\Plugin;

/**
 * protoc-gen-connect-laravel against golden files.
 *
 * fixtures/descriptors.pb holds the test protos as protoc compiled them,
 * and fixtures/protoc-php-files.txt the files `protoc --php_out` wrote for
 * them (scripts/generate.sh makes both). Run with UPDATE_GOLDEN=1 to rewrite
 * the golden files after a deliberate change.
 */
final class PluginTest extends TestCase
{
    private const PROTOS = [
        'naming/v1/library.proto',
        'naming/v1/shared.proto',
        'naming/list/v1/reserved.proto',
        'custom/options.proto',
        'root.proto',
        'fixture/v1/fixture.proto',
    ];

    /**
     * @param list<string> $files
     */
    private static function request(array $files = self::PROTOS, string $parameter = ''): CodeGeneratorRequest
    {
        $set = new FileDescriptorSet();
        $set->mergeFromString((string) file_get_contents(__DIR__.'/fixtures/descriptors.pb'));
        $protoFiles = [];
        foreach ($set->getFile() as $file) {
            $protoFiles[] = $file;
        }

        return new CodeGeneratorRequest($files, $parameter, $protoFiles);
    }

    /**
     * @return array<string, string>
     */
    private static function generate(CodeGeneratorRequest $request): array
    {
        $response = CodeGeneratorResponse::decode(Plugin::respond($request->encode()));
        self::assertNull($response->error, (string) $response->error);

        return $response->files;
    }

    private static function goldenPath(string $file): string
    {
        // The fixture's service files are the ones the tests run with.
        return str_starts_with($file, 'Fixture/')
            ? dirname(__DIR__).'/Fixtures/gen/'.$file
            : __DIR__.'/golden/'.$file;
    }

    public function testGoldenFiles(): void
    {
        $files = self::generate(self::request());
        if (getenv('UPDATE_GOLDEN') === '1') {
            foreach ($files as $name => $content) {
                @mkdir(dirname(self::goldenPath($name)), 0777, true);
                file_put_contents(self::goldenPath($name), $content);
            }
        }
        self::assertSame([
            'Fixture/V1/EchoServiceClient.php',
            'Fixture/V1/EchoServiceDescriptor.php',
            'Fixture/V1/EchoServiceInterface.php',
            'My/Custom/Space/PreThingClient.php',
            'My/Custom/Space/PreThingDescriptor.php',
            'My/Custom/Space/PreThingInterface.php',
            'Naming/PBList/V1/PBEchoClient.php',
            'Naming/PBList/V1/PBEchoDescriptor.php',
            'Naming/PBList/V1/PBEchoInterface.php',
            'Naming/V1/LibraryServiceClient.php',
            'Naming/V1/LibraryServiceDescriptor.php',
            'Naming/V1/LibraryServiceInterface.php',
            'RootServiceClient.php',
            'RootServiceDescriptor.php',
            'RootServiceInterface.php',
        ], self::sorted(array_keys($files)));
        foreach ($files as $name => $content) {
            self::assertFileExists(self::goldenPath($name));
            self::assertSame(file_get_contents(self::goldenPath($name)), $content, $name.' differs from its golden file');
        }
    }

    public function testClassesMatchGooglesPhpGenerator(): void
    {
        $protocFiles = array_filter(array_map('trim', file(__DIR__.'/fixtures/protoc-php-files.txt') ?: []));
        $files = self::generate(self::request(array_slice(self::PROTOS, 0, 5)));
        $checked = 0;
        foreach ($files as $name => $content) {
            // Each service class sits in a folder protoc --php_out also wrote to.
            $dir = dirname($name);
            $sameDir = array_filter($protocFiles, static fn (string $f): bool => dirname($f) === $dir);
            self::assertNotEmpty($sameDir, $name.' is not next to any message class');
            if (! str_ends_with($name, 'Descriptor.php')) {
                continue;
            }
            preg_match_all('/\\\\([A-Za-z0-9_\\\\]+)::class/', $content, $matches);
            foreach ($matches[1] as $class) {
                if (str_starts_with($class, 'Google\\Protobuf\\')) {
                    self::assertTrue(class_exists($class), $class.' is a class of google/protobuf');
                } else {
                    self::assertContains(Names::classFile($class), $protocFiles, $class.' is not a class protoc --php_out wrote');
                }
                $checked++;
            }
        }
        self::assertSame(20, $checked);
    }

    public function testDescriptorContents(): void
    {
        $files = self::generate(self::request(['naming/v1/library.proto']));
        $descriptor = $files['Naming/V1/LibraryServiceDescriptor.php'];
        self::assertStringContainsString("public const NAME = 'naming.v1.LibraryService';", $descriptor);
        self::assertStringContainsString("'GetBook',\n                'getBook',\n                \\Naming\\V1\\Book\\Lookup::class,\n                \\Naming\\V1\\Book::class,\n                \\Wargasipil\\ConnectRpc\\Descriptor\\StreamType::Unary,\n                \\Wargasipil\\ConnectRpc\\Descriptor\\Idempotency::NoSideEffects,", $descriptor);
        self::assertStringContainsString("'get_shelf_v2',\n                'getShelfV2',\n                \\Google\\Protobuf\\GPBEmpty::class,", $descriptor);
        self::assertStringContainsString("StreamType::ServerStream", $descriptor);
        self::assertStringContainsString("StreamType::ClientStream,\n                \\Wargasipil\\ConnectRpc\\Descriptor\\Idempotency::Idempotent", $descriptor);
        self::assertStringContainsString("StreamType::BidiStream", $descriptor);

        $interface = $files['Naming/V1/LibraryServiceInterface.php'];
        self::assertStringContainsString(' * on two lines, with a *&#47; and an &#64;tag in it.', $interface);
        self::assertStringContainsString('public function listBooks(\\Naming\\V1\\Shelf $request, \\Wargasipil\\ConnectRpc\\Context $ctx): iterable;', $interface);
        self::assertStringNotContainsString('function putBooks', $interface);
    }

    public function testGeneratedCodeIsValidPhp(): void
    {
        $dir = sys_get_temp_dir().'/connect-plugin-lint-'.getmypid();
        @mkdir($dir);
        try {
            foreach (self::generate(self::request()) as $name => $content) {
                $path = $dir.'/'.md5($name).'.php';
                file_put_contents($path, $content);
                exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1', $output, $status);
                self::assertSame(0, $status, $name.': '.implode("\n", $output));
                unlink($path);
            }
        } finally {
            @rmdir($dir);
        }
    }

    public function testBinaryReadsStdinAndWritesStdout(): void
    {
        $request = self::request(['naming/v1/library.proto'])->encode();
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2).'/bin/protoc-gen-connect-laravel'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fwrite($pipes[0], $request);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $err);
        self::assertSame(Plugin::respond($request), $out, 'the binary output is the raw response bytes');
    }

    public function testErrorsAreReportedToProtoc(): void
    {
        self::assertSame(
            'protoc-gen-connect-laravel takes no options, got "foo=bar"',
            CodeGeneratorResponse::decode(Plugin::respond(self::request(parameter: 'foo=bar')->encode()))->error,
        );
        self::assertStringContainsString('cannot decode', (string) CodeGeneratorResponse::decode(Plugin::respond("\x7a\x05hello"))->error);

        // Two methods that become the same PHP method.
        $request = self::request(['root.proto']);
        $root = self::file($request, 'root.proto');
        $method = $root->getService()[0]->getMethod()[0];
        $copy = clone $method;
        $copy->setName('call');
        $root->getService()[0]->getMethod()[] = $copy;
        self::assertSame(
            'RootService: methods Call and call both become PHP method call()',
            CodeGeneratorResponse::decode(Plugin::respond($request->encode()))->error,
        );

        // A service whose generated class collides with a message class.
        $request = self::request(['root.proto']);
        $root = self::file($request, 'root.proto');
        $root->getService()[0]->setName('Root');
        $root->getMessageType()[0]->setName('RootClient');
        $root->getService()[0]->getMethod()[0]->setInputType('.RootClient')->setOutputType('.RootClient');
        self::assertStringContainsString(
            'generated class RootClient has the same name as a message or enum class',
            (string) CodeGeneratorResponse::decode(Plugin::respond($request->encode()))->error,
        );
    }

    public function testNames(): void
    {
        self::assertSame('Greet\\V1', Names::phpName('greet.v1'));
        self::assertSame('Foo\\PBList\\PBClass', Names::phpName('foo.list.class'));
        self::assertSame('Snake_case\\X', Names::phpName('snake_case.x'));
        self::assertSame('getUser', Names::camelCase('GetUser', false));
        self::assertSame('getUserV2', Names::camelCase('get_user_v2', false));
        self::assertSame('getUser2Fa', Names::camelCase('GetUser2fa', false), 'protobuf capitalises after a digit');
        self::assertTrue(Names::isReserved('LIST'));
        self::assertFalse(Names::isReserved('lists'));
        $this->expectException(\InvalidArgumentException::class);
        Names::assertValidNamespace('Evil;echo');
    }

    private static function file(CodeGeneratorRequest $request, string $name): FileDescriptorProto
    {
        foreach ($request->protoFiles as $file) {
            if ($file->getName() === $name) {
                return $file;
            }
        }
        self::fail('no file '.$name);
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
