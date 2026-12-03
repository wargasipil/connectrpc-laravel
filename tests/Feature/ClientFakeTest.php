<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Feature;

use Fixture\V1\CountRequest;
use Fixture\V1\CountResponse;
use Fixture\V1\EchoRequest;
use Fixture\V1\EchoResponse;
use Fixture\V1\EchoServiceClient;
use Fixture\V1\ErrorInfo;
use Fixture\V1\FailRequest;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Wargasipil\ConnectRpc\Client\CallOptions;
use Wargasipil\ConnectRpc\Client\ClientOptions;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Testing\ConnectFake;
use Wargasipil\ConnectRpc\Tests\TestCase;
use Wargasipil\ConnectRpc\Wire\Envelope;
use Wargasipil\ConnectRpc\Wire\Gzip;

/**
 * The typed client against Http::fake(): what it sends, and how it reads
 * responses, errors and streams.
 */
final class ClientFakeTest extends TestCase
{
    private const BASE = 'https://rpc.test/api';

    public function testUnaryProtoCall(): void
    {
        Http::fake([
            'rpc.test/api/fixture.v1.EchoService/Echo' => ConnectFake::response(
                new EchoResponse(['text' => 'faked']),
                headers: ['X-Reply' => 'yes'],
                trailers: ['x-done' => 'ok'],
            ),
        ]);
        $headers = [];
        $trailers = [];
        $client = new EchoServiceClient(self::BASE, new ClientOptions(headers: ['x-client' => 'c']));
        $reply = $client->echo(new EchoRequest(['text' => 'hi']), new CallOptions(
            headers: ['x-call' => 'd', 'x-data-bin' => "\x01\x02"],
            timeoutMs: 1500,
            onHeader: function (array $h) use (&$headers): void {
                $headers = $h;
            },
            onTrailer: function (array $t) use (&$trailers): void {
                $trailers = $t;
            },
        ));

        self::assertSame('faked', $reply->getText());
        self::assertSame(['yes'], $headers['x-reply']);
        self::assertSame(['ok'], $trailers['x-done']);
        Http::assertSent(static function (Request $request): bool {
            $message = new EchoRequest();
            $message->mergeFromString($request->body());

            return $request->method() === 'POST'
                && $request->url() === self::BASE.'/fixture.v1.EchoService/Echo'
                && $request->header('Content-Type') === ['application/proto']
                && $request->header('Connect-Protocol-Version') === ['1']
                && $request->header('Connect-Timeout-Ms') === ['1500']
                && $request->header('X-Client') === ['c']
                && $request->header('X-Call') === ['d']
                && $request->header('X-Data-Bin') === ['AQI']
                && $message->getText() === 'hi';
        });
    }

    public function testUnaryJsonCall(): void
    {
        Http::fake(['*' => ConnectFake::response(new EchoResponse(['text' => 'json', 'number' => 1 << 40]), 'json')]);
        $client = new EchoServiceClient(self::BASE, new ClientOptions(codec: 'json'));
        $reply = $client->echo(new EchoRequest(['text' => 'hi']));
        self::assertSame(1 << 40, (int) $reply->getNumber());
        Http::assertSent(static fn (Request $r): bool => $r->header('Content-Type') === ['application/json']
            && json_decode($r->body(), true) === ['text' => 'hi']);
    }

    public function testErrorResponse(): void
    {
        Http::fake(['*' => ConnectFake::error(Code::NotFound, 'no such thing', [new ErrorInfo(['reason' => 'GONE'])], ['x-meta' => 'm'])]);
        try {
            (new EchoServiceClient(self::BASE))->fail(new FailRequest());
            self::fail('expected an error');
        } catch (ConnectException $e) {
            self::assertSame(Code::NotFound, $e->code());
            self::assertSame('no such thing', $e->rawMessage());
            self::assertSame('GONE', $e->findDetail(ErrorInfo::class)?->getReason());
            self::assertSame(['m'], $e->metadata()['x-meta']);
        }
    }

    public function testNonConnectErrorsUseTheHttpStatus(): void
    {
        Http::fake(['*' => Http::sequence()
            ->pushResponse(Http::response('<html>Bad gateway</html>', 502, ['Content-Type' => 'text/html']))
            ->pushResponse(Http::response('{"message":"no code"}', 404, ['Content-Type' => 'application/json']))
            ->pushResponse(Http::response('<html>', 200, ['Content-Type' => 'text/html']))
            ->pushResponse(Http::response('{}', 200, ['Content-Type' => 'application/json'])),
        ]);
        $this->assertCallFails(Code::Unavailable, 'HTTP status 502 Bad Gateway');
        $this->assertCallFails(Code::Unimplemented);
        $this->assertCallFails(Code::Unknown);
        $this->assertCallFails(Code::Internal, 'invalid content-type: "application/json"; expecting "application/proto"');
    }

    public function testNetworkFailureIsUnavailable(): void
    {
        Http::fake(static fn (Request $request) => throw new GuzzleConnectException('Connection refused', $request->toPsrRequest()));
        $this->assertCallFails(Code::Unavailable);
    }

    public function testGetForNoSideEffectMethods(): void
    {
        Http::fake(['*' => ConnectFake::response(new EchoResponse(['text' => 'got']))]);
        $client = new EchoServiceClient(self::BASE, new ClientOptions(useGet: true));
        self::assertSame('got', $client->get(new EchoRequest(['text' => 'q']))->getText());
        $client->echo(new EchoRequest(['text' => 'q']));

        $sent = Http::recorded();
        self::assertCount(2, $sent);
        [$get] = $sent[0];
        self::assertSame('GET', $get->method());
        self::assertStringStartsWith(self::BASE.'/fixture.v1.EchoService/Get?connect=v1&base64=1&encoding=proto&message=', $get->url(), 'parameters in the order the protocol recommends');
        parse_str((string) parse_url($get->url(), PHP_URL_QUERY), $query);
        self::assertSame('v1', $query['connect']);
        self::assertSame('proto', $query['encoding']);
        self::assertSame('1', $query['base64']);
        self::assertSame((new EchoRequest(['text' => 'q']))->serializeToString(), base64_decode(strtr((string) $query['message'], '-_', '+/')));
        self::assertSame('POST', $sent[1][0]->method(), 'only NO_SIDE_EFFECTS methods use GET');
    }

    public function testGzipBothWays(): void
    {
        $big = str_repeat('zip ', 1000);
        Http::fake(['*' => Http::response(
            Gzip::compress((new EchoResponse(['text' => $big]))->serializeToString()),
            200,
            ['Content-Type' => 'application/proto', 'Content-Encoding' => 'gzip'],
        )]);
        $client = new EchoServiceClient(self::BASE, new ClientOptions(gzipRequests: true));
        self::assertSame($big, $client->echo(new EchoRequest(['text' => $big]))->getText());
        Http::assertSent(static function (Request $r) use ($big): bool {
            $message = new EchoRequest();
            $message->mergeFromString(Gzip::decompress($r->body()));

            return $r->header('Content-Encoding') === ['gzip'] && $r->header('Accept-Encoding') === ['gzip'] && $message->getText() === $big;
        });
    }

    public function testServerStream(): void
    {
        Http::fake(['*' => ConnectFake::stream(
            [new CountResponse(['number' => 1]), new CountResponse(['number' => 2])],
            trailers: ['x-total' => '2'],
            headers: ['x-count' => '2'],
        )]);
        $stream = (new EchoServiceClient(self::BASE))->count(new CountRequest(['count' => 2]));
        self::assertSame(['2'], $stream->headers()['x-count']);
        $numbers = [];
        foreach ($stream as $message) {
            $numbers[] = $message->getNumber();
        }
        self::assertSame([1, 2], $numbers);
        self::assertSame(['x-total' => ['2']], $stream->trailers());
        Http::assertSent(static fn (Request $r): bool => $r->header('Content-Type') === ['application/connect+proto']
            && Envelope::decodeAll($r->body())[0]->data === (new CountRequest(['count' => 2]))->serializeToString());
    }

    public function testServerStreamEndingInAnError(): void
    {
        Http::fake(['*' => ConnectFake::stream(
            [new CountResponse(['number' => 1])],
            new ConnectException(Code::ResourceExhausted, 'enough', [new ErrorInfo(['reason' => 'MAX'])]),
            ['x-total' => '1'],
        )]);
        $numbers = [];
        try {
            foreach ((new EchoServiceClient(self::BASE))->count(new CountRequest()) as $message) {
                $numbers[] = $message->getNumber();
            }
            self::fail('expected an error');
        } catch (ConnectException $e) {
            self::assertSame(Code::ResourceExhausted, $e->code());
            self::assertSame('MAX', $e->findDetail(ErrorInfo::class)?->getReason());
            self::assertSame(['1'], $e->metadata()['x-total']);
        }
        self::assertSame([1], $numbers);
    }

    public function testStreamWithoutEndIsAnError(): void
    {
        Http::fake(['*' => Http::response(Envelope::encode(0, ''), 200, ['Content-Type' => 'application/connect+proto'])]);
        $this->expectException(ConnectException::class);
        $this->expectExceptionMessage('missing end-of-stream message');
        iterator_to_array((new EchoServiceClient(self::BASE))->count(new CountRequest()));
    }

    public function testErrorsWithoutAKnownCode(): void
    {
        Http::fake(['*' => Http::sequence()
            // Unary: the code comes from the HTTP status.
            ->pushResponse(Http::response('{"code":"foobar","message":"oops"}', 429, ['Content-Type' => 'application/json']))
            // Stream: an end-of-stream error without a code is "unknown".
            ->pushResponse(Http::response(Envelope::encode(Envelope::END_STREAM, '{"error":{"message":"oops"}}'), 200, ['Content-Type' => 'application/connect+proto'])),
        ]);
        $this->assertCallFails(Code::Unavailable, 'oops');
        try {
            iterator_to_array((new EchoServiceClient(self::BASE))->count(new CountRequest()));
            self::fail('expected an error');
        } catch (ConnectException $e) {
            self::assertSame(Code::Unknown, $e->code());
            self::assertSame('oops', $e->rawMessage());
        }
    }

    private function assertCallFails(Code $code, ?string $message = null): void
    {
        try {
            (new EchoServiceClient(self::BASE))->echo(new EchoRequest());
            self::fail('expected a '.$code->value.' error');
        } catch (ConnectException $e) {
            self::assertSame($code, $e->code(), $e->getMessage());
            if ($message !== null) {
                self::assertSame($message, $e->rawMessage());
            }
        }
    }
}
