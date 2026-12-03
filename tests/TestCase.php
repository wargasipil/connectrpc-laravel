<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests;

use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Testbench;
use Wargasipil\ConnectRpc\Laravel\ConnectServiceProvider;
use Wargasipil\ConnectRpc\Wire\Envelope;

/**
 * A Laravel app (Orchestra Testbench) with the package and the test routes
 * of tests/Fixtures/routes.php.
 */
abstract class TestCase extends Testbench
{
    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [ConnectServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        require __DIR__.'/Fixtures/routes.php';
    }

    /**
     * Sends a raw RPC request.
     *
     * @param array<string, string> $headers
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function rpc(string $path, string $body, array $headers = [], string $method = 'POST'): TestResponse
    {
        return $this->call($method, $path, [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    /**
     * The body of a response, streamed or not.
     *
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    protected static function body(TestResponse $response): string
    {
        $base = $response->baseResponse;
        if ($base instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            return $response->streamedContent();
        }

        return (string) $base->getContent();
    }

    /**
     * @return list<Envelope>
     */
    protected static function envelopes(string $body): array
    {
        return Envelope::decodeAll($body);
    }
}
