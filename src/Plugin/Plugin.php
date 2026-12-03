<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Plugin;

/**
 * The protoc plugin's entry point: reads a CodeGeneratorRequest from
 * stdin and writes a CodeGeneratorResponse to stdout.
 */
final class Plugin
{
    /**
     * Runs the plugin over the given streams. Returns the exit code.
     *
     * @param resource $in
     * @param resource $out
     * @param resource $err
     */
    public static function run($in, $out, $err): int
    {
        $input = stream_get_contents($in);
        if ($input === false) {
            fwrite($err, "protoc-gen-connect-laravel: cannot read the request from stdin\n");

            return 1;
        }
        if ($input === '' && function_exists('stream_isatty') && stream_isatty($in)) {
            fwrite($err, "protoc-gen-connect-laravel is a protoc plugin: run it from buf or protoc, not by hand.\n");

            return 1;
        }

        fwrite($out, self::respond($input));

        return 0;
    }

    /**
     * Turns an encoded request into an encoded response. Problems with the
     * .proto files are reported in the response, as protoc expects.
     */
    public static function respond(string $request): string
    {
        try {
            $files = (new Generator())->generate(CodeGeneratorRequest::decode($request));
            $response = new CodeGeneratorResponse($files);
        } catch (\InvalidArgumentException|\UnexpectedValueException $e) {
            $response = new CodeGeneratorResponse([], $e->getMessage());
        }

        return $response->encode();
    }
}
