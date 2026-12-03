<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Feature;

use Fixture\V1\EchoRequest;
use Fixture\V1\EchoResponse;
use Fixture\V1\ErrorInfo;
use Fixture\V1\FailRequest;
use Wargasipil\ConnectRpc\Tests\TestCase;
use Wargasipil\ConnectRpc\Wire\ConnectErrorJson;
use Wargasipil\ConnectRpc\Wire\Envelope;
use Wargasipil\ConnectRpc\Wire\Gzip;

/**
 * The Connect protocol's unary calls: POST with proto or JSON, GET,
 * compression, timeouts, limits and errors.
 */
final class ConnectUnaryTest extends TestCase
{
    private const ECHO = '/api/fixture.v1.EchoService/Echo';

    public function testProtoCall(): void
    {
        $request = new EchoRequest(['text' => 'hi', 'number' => 42, 'blob' => "\x00\xff", 'tags' => ['a', 'b']]);
        $response = $this->rpc(self::ECHO, $request->serializeToString(), [
            'Content-Type' => 'application/proto',
            'Connect-Protocol-Version' => '1',
            'X-Test-Name' => 'value',
            'X-Test-Data-Bin' => 'AQID',
        ]);

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/proto');
        $response->assertHeader('x-echo-text', 'hi');
        $response->assertHeader('x-echo-bin', 'AAH+/w');
        $response->assertHeader('trailer-x-echo-trailer', 'done');
        $response->assertHeader('accept-encoding', 'gzip');
        $message = new EchoResponse();
        $message->mergeFromString(self::body($response));
        self::assertSame('hi', $message->getText());
        self::assertSame(42, (int) $message->getNumber());
        self::assertSame("\x00\xff", $message->getBlob());
        self::assertSame(['a', 'b'], iterator_to_array($message->getTags()));
        self::assertSame('connect', $message->getProtocol());
        self::assertSame('proto', $message->getCodec());
        self::assertSame('POST', $message->getHttpMethod());
        self::assertSame(['x-test-name' => 'value', 'x-test-data-bin' => '010203'], iterator_to_array($message->getTestHeaders()));
    }

    public function testJsonCall(): void
    {
        $response = $this->rpc(self::ECHO, '{"text":"hi","number":"7","unknownField":true}', [
            'Content-Type' => 'application/json; charset=utf-8',
        ]);
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/json; charset=utf-8');
        $json = json_decode(self::body($response), true);
        self::assertSame('hi', $json['text']);
        self::assertSame('7', $json['number']);
        self::assertSame('json', $json['codec']);
    }

    public function testGetWithBase64Proto(): void
    {
        $message = rtrim(strtr(base64_encode((new EchoRequest(['text' => "\n trimmed? no "]))->serializeToString()), '+/', '-_'), '=');
        $response = $this->get('/api/fixture.v1.EchoService/Get?connect=v1&encoding=proto&base64=1&message='.$message);
        $response->assertOk();
        $response->assertHeader('Vary', 'Accept-Encoding');
        $response->assertHeader('x-echo-text', '  trimmed? no ', 'line breaks in header values become spaces');
        $reply = new EchoResponse();
        $reply->mergeFromString(self::body($response));
        self::assertSame("\n trimmed? no ", $reply->getText(), 'query values are read raw, untouched by TrimStrings');
        self::assertSame('GET', $reply->getHttpMethod());
    }

    public function testGetWithJson(): void
    {
        $response = $this->get('/api/fixture.v1.EchoService/Get?encoding=json&message='.rawurlencode('{"text":"a+b c"}'));
        $response->assertOk();
        self::assertSame('a+b c', json_decode(self::body($response), true)['text']);
    }

    public function testGetErrors(): void
    {
        $this->get('/api/fixture.v1.EchoService/Get?message=x')
            ->assertStatus(400)->assertJson(['code' => 'invalid_argument', 'message' => 'missing encoding parameter']);
        $this->get('/api/fixture.v1.EchoService/Get?encoding=json')
            ->assertStatus(400)->assertJson(['code' => 'invalid_argument', 'message' => 'missing message parameter']);
        $this->get('/api/fixture.v1.EchoService/Get?encoding=json&message=%7B%7D&connect=v2')
            ->assertStatus(400)->assertJson(['code' => 'invalid_argument']);
        $this->get('/api/fixture.v1.EchoService/Get?encoding=xml&message=x')->assertStatus(415);
        // Methods without NO_SIDE_EFFECTS have no GET route.
        $this->get('/api/fixture.v1.EchoService/Echo?encoding=json&message=%7B%7D')->assertStatus(405);
    }

    public function testLaravelJsonTestHelpers(): void
    {
        // As the README shows: a JSON unary call is a JSON POST.
        $this->postJson(self::ECHO, ['text' => 'from postJson'])
            ->assertOk()
            ->assertJson(['text' => 'from postJson', 'codec' => 'json']);
        $this->postJson('/api/fixture.v1.EchoService/Fail', ['code' => 'not_found', 'message' => 'nope'])
            ->assertStatus(404)
            ->assertJson(['code' => 'not_found', 'message' => 'nope']);
    }

    public function testGzipRequestAndResponse(): void
    {
        $text = str_repeat('compressible ', 300);
        $body = Gzip::compress((new EchoRequest(['text' => $text]))->serializeToString());
        $response = $this->rpc(self::ECHO, $body, [
            'Content-Type' => 'application/proto',
            'Content-Encoding' => 'gzip',
            'Accept-Encoding' => 'br, gzip',
        ]);
        $response->assertOk();
        $response->assertHeader('Content-Encoding', 'gzip');
        $reply = new EchoResponse();
        $reply->mergeFromString(Gzip::decompress(self::body($response)));
        self::assertSame($text, $reply->getText());

        // Small responses are not worth compressing.
        $small = $this->rpc(self::ECHO, (new EchoRequest(['text' => 'x']))->serializeToString(), [
            'Content-Type' => 'application/proto',
            'Accept-Encoding' => 'gzip',
        ]);
        $small->assertHeaderMissing('Content-Encoding');
    }

    public function testUnknownCompressionIsUnimplemented(): void
    {
        $this->rpc(self::ECHO, 'x', ['Content-Type' => 'application/proto', 'Content-Encoding' => 'br'])
            ->assertStatus(501)
            ->assertJson(['code' => 'unimplemented', 'message' => 'unknown compression "br": supported encodings are gzip']);
    }

    public function testUnsupportedContentTypeIs415(): void
    {
        $this->rpc(self::ECHO, '{}', ['Content-Type' => 'text/plain'])
            ->assertStatus(415)
            ->assertHeader('Accept-Post');
        // A streaming content type on a unary method.
        $this->rpc(self::ECHO, Envelope::encode(0, ''), ['Content-Type' => 'application/connect+proto'])->assertStatus(415);
        // Plain gRPC needs HTTP/2 trailers and is not served.
        $this->rpc(self::ECHO, Envelope::encode(0, ''), ['Content-Type' => 'application/grpc'])->assertStatus(415);
    }

    public function testProtocolVersionMustBeOne(): void
    {
        $this->rpc(self::ECHO, '{}', ['Content-Type' => 'application/json', 'Connect-Protocol-Version' => '2'])
            ->assertStatus(400)->assertJson(['code' => 'invalid_argument']);
    }

    public function testBadMessageIsInvalidArgument(): void
    {
        $this->rpc(self::ECHO, '{"text":', ['Content-Type' => 'application/json'])
            ->assertStatus(400)->assertJson(['code' => 'invalid_argument']);
        $this->rpc(self::ECHO, "\x0a\x09abc", ['Content-Type' => 'application/proto'])
            ->assertStatus(400)->assertJson(['code' => 'invalid_argument']);
    }

    public function testTimeoutReachesTheHandler(): void
    {
        $response = $this->rpc(self::ECHO, '{}', ['Content-Type' => 'application/json', 'Connect-Timeout-Ms' => '5000']);
        $response->assertOk();
        self::assertSame('5000', json_decode(self::body($response), true)['timeoutMs']);
    }

    public function testHandlerPastTheDeadlineAnswersDeadlineExceeded(): void
    {
        $this->rpc(self::ECHO, '{"delayMs":120}', ['Content-Type' => 'application/json', 'Connect-Timeout-Ms' => '50'])
            ->assertStatus(504)->assertJson(['code' => 'deadline_exceeded']);
    }

    public function testInvalidTimeoutIsInvalidArgument(): void
    {
        $this->rpc(self::ECHO, '{}', ['Content-Type' => 'application/json', 'Connect-Timeout-Ms' => '12345678901'])
            ->assertStatus(400)->assertJson(['code' => 'invalid_argument']);
    }

    public function testMessageSizeLimits(): void
    {
        config(['connect.max_message_size' => 100, 'connect.max_decompressed_size' => 200]);
        $this->app->forgetInstance(\Wargasipil\ConnectRpc\Server\Server::class);

        $this->rpc(self::ECHO, json_encode(['text' => str_repeat('a', 200)]) ?: '', ['Content-Type' => 'application/json'])
            ->assertStatus(429)->assertJson(['code' => 'resource_exhausted']);

        // Small on the wire, too big once decompressed.
        $bomb = Gzip::compress((new EchoRequest(['text' => str_repeat('a', 5000)]))->serializeToString());
        self::assertLessThan(100, strlen($bomb));
        $this->rpc(self::ECHO, $bomb, ['Content-Type' => 'application/proto', 'Content-Encoding' => 'gzip'])
            ->assertStatus(429)->assertJson(['code' => 'resource_exhausted']);
    }

    public function testErrorWithDetailsHeadersAndTrailers(): void
    {
        $request = new FailRequest(['code' => 'already_exists', 'message' => 'taken ✓', 'with_detail' => true]);
        $response = $this->rpc('/api/fixture.v1.EchoService/Fail', $request->serializeToString(), ['Content-Type' => 'application/proto']);

        $response->assertStatus(409);
        $response->assertHeader('Content-Type', 'application/json');
        $response->assertHeader('x-before-error', 'yes');
        $response->assertHeader('x-error-meta', 'meta-value');
        $response->assertHeader('trailer-x-trailer-error', 'yes');
        $error = ConnectErrorJson::fromArray(json_decode(self::body($response), true));
        self::assertNotNull($error);
        self::assertSame('already_exists', $error->code()->value);
        self::assertSame('taken ✓', $error->rawMessage());
        self::assertSame('TEST_REASON', $error->findDetail(ErrorInfo::class)?->getReason());
    }

    public function testLaravelExceptionsFromHandlers(): void
    {
        $cases = [
            'laravel-validation' => [400, 'invalid_argument', 'name: The name field is required.; email: The email field must be a valid email address.'],
            'laravel-model' => [404, 'not_found', 'No query results for model [App\\Models\\User] 7'],
            'laravel-authentication' => [401, 'unauthenticated', 'Unauthenticated.'],
            'laravel-authorization' => [403, 'permission_denied', 'Not your post.'],
            'http-404' => [501, 'unimplemented', 'Not Found'],
            'http-503' => [503, 'unavailable', 'Down for maintenance.'],
            'runtime' => [500, 'internal', 'internal error'],
        ];
        foreach ($cases as $code => [$status, $connectCode, $message]) {
            $this->rpc('/api/fixture.v1.EchoService/Fail', json_encode(['code' => $code]) ?: '', ['Content-Type' => 'application/json'])
                ->assertStatus($status)
                ->assertExactJson(['code' => $connectCode, 'message' => $message]);
        }
    }

    public function testDebugShowsUnexpectedMessages(): void
    {
        config(['connect.debug' => true]);
        $this->app->forgetInstance(\Wargasipil\ConnectRpc\Server\Server::class);
        $this->rpc('/api/fixture.v1.EchoService/Fail', '{"code":"runtime"}', ['Content-Type' => 'application/json'])
            ->assertStatus(500)
            ->assertJson(['code' => 'internal', 'message' => 'RuntimeException: secret database password in this message']);
    }

    public function testClientStreamingMethodIsUnimplemented(): void
    {
        $this->rpc('/api/fixture.v1.EchoService/Collect', Envelope::encode(0, ''), ['Content-Type' => 'application/connect+proto'])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/connect+proto');
        $response = $this->rpc('/api/fixture.v1.EchoService/Collect', Envelope::encode(0, ''), ['Content-Type' => 'application/connect+json']);
        $end = self::envelopes(self::body($response))[0];
        self::assertTrue($end->isEndStream());
        self::assertSame('unimplemented', json_decode($end->data, true)['error']['code']);
    }
}
