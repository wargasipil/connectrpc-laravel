<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Fixtures;

use Fixture\V1\CountRequest;
use Fixture\V1\CountResponse;
use Fixture\V1\EchoRequest;
use Fixture\V1\EchoResponse;
use Fixture\V1\EchoServiceInterface;
use Fixture\V1\ErrorInfo;
use Fixture\V1\FailRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Context;

/**
 * The handler of fixture.v1.EchoService used by the tests and the interop
 * server.
 */
final class EchoHandler implements EchoServiceInterface
{
    public function echo(EchoRequest $request, Context $ctx): EchoResponse
    {
        if ($request->getDelayMs() > 0) {
            usleep($request->getDelayMs() * 1000);
        }
        $testHeaders = [];
        foreach ($ctx->headers() as $name => $values) {
            if (! str_starts_with($name, 'x-test-')) {
                continue;
            }
            $testHeaders[$name] = str_ends_with($name, '-bin')
                ? bin2hex((string) $ctx->binaryHeader($name))
                : implode(',', $values);
        }
        $user = $ctx->user();
        $response = new EchoResponse([
            'text' => $request->getText(),
            'number' => $request->getNumber(),
            'blob' => $request->getBlob(),
            'tags' => iterator_to_array($request->getTags()),
            'protocol' => $ctx->protocol()->value,
            'codec' => $ctx->codec(),
            'timeout_ms' => $ctx->timeoutMs() ?? 0,
            'http_method' => $ctx->request()->getMethod(),
            'test_headers' => $testHeaders,
            'user' => is_object($user) && isset($user->name) ? (string) $user->name : '',
        ]);
        $ctx->setResponseHeader('x-echo-text', $request->getText());
        $ctx->setResponseHeader('x-echo-bin', "\x00\x01\xfe\xff");
        $ctx->setResponseTrailer('x-echo-trailer', 'done');

        return $response;
    }

    public function get(EchoRequest $request, Context $ctx): EchoResponse
    {
        return $this->echo($request, $ctx);
    }

    public function count(CountRequest $request, Context $ctx): iterable
    {
        $ctx->setResponseHeader('x-count', (string) $request->getCount());
        if ($request->getFailCode() === 'early') {
            throw new ConnectException(Code::FailedPrecondition, 'failed before the first message');
        }
        for ($i = 1; $i <= $request->getCount(); $i++) {
            if ($request->getDelayMs() > 0) {
                usleep($request->getDelayMs() * 1000);
            }
            yield new CountResponse(['number' => $i, 'padding' => str_repeat('x', 2000)]);
        }
        $ctx->setResponseTrailer('x-total', (string) $request->getCount());
        if ($request->getFailCode() !== '') {
            throw new ConnectException(
                Code::from($request->getFailCode()),
                $request->getFailMessage(),
                [new ErrorInfo(['reason' => 'COUNT_FAILED', 'domain' => 'fixture'])],
            );
        }
    }

    public function fail(FailRequest $request, Context $ctx): EchoResponse
    {
        $ctx->setResponseHeader('x-before-error', 'yes');
        $ctx->setResponseTrailer('x-trailer-error', 'yes');

        throw match ($request->getCode()) {
            'laravel-validation' => ValidationException::withMessages([
                'name' => 'The name field is required.',
                'email' => ['The email field must be a valid email address.'],
            ]),
            'laravel-model' => (new ModelNotFoundException())->setModel('App\\Models\\User', [7]),
            'laravel-authentication' => new AuthenticationException(),
            'laravel-authorization' => new AuthorizationException('Not your post.'),
            'http-404' => new HttpException(404, ''),
            'http-503' => new HttpException(503, 'Down for maintenance.'),
            'runtime' => new \RuntimeException('secret database password in this message'),
            default => new ConnectException(
                Code::from($request->getCode()),
                $request->getMessage(),
                $request->getWithDetail() ? [new ErrorInfo(['reason' => 'TEST_REASON', 'domain' => 'fixture'])] : [],
                ['x-error-meta' => 'meta-value'],
            ),
        };
    }
}
