<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Feature;

use Fixture\V1\CountRequest;
use Fixture\V1\CountResponse;
use Fixture\V1\EchoRequest;
use Fixture\V1\EchoResponse;
use Fixture\V1\ErrorInfo;
use Fixture\V1\FailRequest;
use Wargasipil\ConnectRpc\Tests\TestCase;
use Wargasipil\ConnectRpc\Wire\Envelope;
use Wargasipil\ConnectRpc\Wire\GrpcStatus;
use Wargasipil\ConnectRpc\Wire\Gzip;
use Wargasipil\ConnectRpc\Wire\Headers;

/**
 * gRPC-Web: binary, JSON and text bodies; status in the trailers frame;
 * trailers-only responses for early errors.
 */
final class GrpcWebTest extends TestCase
{
    public function testUnaryBinary(): void
    {
        $request = new EchoRequest(['text' => 'web']);
        $response = $this->rpc('/api/fixture.v1.EchoService/Echo', Envelope::encode(0, $request->serializeToString()), [
            'Content-Type' => 'application/grpc-web',
            'X-Grpc-Web' => '1',
            'Grpc-Timeout' => '3S',
        ]);
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/grpc-web+proto');
        $response->assertHeader('x-echo-text', 'web');
        $response->assertHeader('grpc-accept-encoding', 'gzip');

        [$data, $trailer] = self::envelopes(self::body($response));
        $message = new EchoResponse();
        $message->mergeFromString($data->data);
        self::assertSame('web', $message->getText());
        self::assertSame('grpc-web', $message->getProtocol());
        self::assertSame(3000, (int) $message->getTimeoutMs());
        self::assertTrue($trailer->isTrailer());
        self::assertSame(['x-echo-trailer' => ['done'], 'grpc-status' => ['0']], Headers::parseTrailerBlock($trailer->data));
    }

    public function testUnaryJson(): void
    {
        $response = $this->rpc('/api/fixture.v1.EchoService/Echo', Envelope::encode(0, '{"text":"json web"}'), [
            'Content-Type' => 'application/grpc-web+json',
        ]);
        $response->assertHeader('Content-Type', 'application/grpc-web+json');
        [$data] = self::envelopes(self::body($response));
        self::assertSame('json web', json_decode($data->data, true)['text']);
        self::assertSame('json', json_decode($data->data, true)['codec']);
    }

    public function testUnaryText(): void
    {
        // Browsers may send the request in several base64 pieces.
        $frame = Envelope::encode(0, (new EchoRequest(['text' => 'text mode']))->serializeToString());
        $body = base64_encode(substr($frame, 0, 4)).base64_encode(substr($frame, 4));
        $response = $this->rpc('/api/fixture.v1.EchoService/Echo', $body, ['Content-Type' => 'application/grpc-web-text']);
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/grpc-web-text');
        [$data, $trailer] = self::envelopes((string) base64_decode(self::body($response), true));
        $message = new EchoResponse();
        $message->mergeFromString($data->data);
        self::assertSame('text mode', $message->getText());
        self::assertSame(['0'], Headers::parseTrailerBlock($trailer->data)['grpc-status']);
    }

    public function testErrorWithHeadersGoesInTheTrailersFrame(): void
    {
        $request = new FailRequest(['code' => 'not_found', 'message' => 'gone 100%', 'with_detail' => true]);
        $response = $this->rpc('/api/fixture.v1.EchoService/Fail', Envelope::encode(0, $request->serializeToString()), [
            'Content-Type' => 'application/grpc-web+proto',
        ]);
        $response->assertOk();
        $response->assertHeader('x-before-error', 'yes');
        $response->assertHeaderMissing('grpc-status');
        $envelopes = self::envelopes(self::body($response));
        self::assertCount(1, $envelopes);
        $trailers = Headers::parseTrailerBlock($envelopes[0]->data);
        self::assertSame(['5'], $trailers['grpc-status']);
        self::assertSame(['gone 100%25'], $trailers['grpc-message']);
        self::assertSame(['yes'], $trailers['x-trailer-error']);
        self::assertSame(['meta-value'], $trailers['x-error-meta']);
        $error = GrpcStatus::fromTrailers($trailers);
        self::assertSame('gone 100%', $error?->rawMessage());
        self::assertSame('TEST_REASON', $error?->findDetail(ErrorInfo::class)?->getReason());
    }

    public function testEarlyErrorIsTrailersOnly(): void
    {
        $response = $this->rpc('/api/fixture.v1.EchoService/Echo', Envelope::encode(0, 'garbage'), [
            'Content-Type' => 'application/grpc-web+proto',
        ]);
        $response->assertOk();
        $response->assertHeader('grpc-status', '3');
        self::assertSame('', self::body($response));

        $this->rpc('/api/fixture.v1.EchoService/Echo', Envelope::encode(0, ''), [
            'Content-Type' => 'application/grpc-web+proto',
            'Grpc-Timeout' => 'soon',
        ])->assertHeader('grpc-status', '3');

        $this->rpc('/api/fixture.v1.EchoService/Echo', Envelope::encode(0, ''), [
            'Content-Type' => 'application/grpc-web+proto',
            'Grpc-Encoding' => 'snappy',
        ])->assertHeader('grpc-status', '12');

        $this->rpc('/api/fixture.v1.EchoService/Collect', Envelope::encode(0, ''), [
            'Content-Type' => 'application/grpc-web+proto',
        ])->assertHeader('grpc-status', '12');
    }

    public function testServerStream(): void
    {
        $request = new CountRequest(['count' => 2, 'fail_code' => 'aborted', 'fail_message' => 'stop']);
        $response = $this->rpc('/api/fixture.v1.EchoService/Count', Envelope::encode(0, $request->serializeToString()), [
            'Content-Type' => 'application/grpc-web+proto',
        ]);
        $response->assertOk();
        $response->assertHeader('x-count', '2');
        $envelopes = self::envelopes(self::body($response));
        self::assertCount(3, $envelopes);
        $message = new CountResponse();
        $message->mergeFromString($envelopes[1]->data);
        self::assertSame(2, $message->getNumber());
        $trailers = Headers::parseTrailerBlock($envelopes[2]->data);
        self::assertSame(['10'], $trailers['grpc-status']);
        self::assertSame(['stop'], $trailers['grpc-message']);
        self::assertSame(['2'], $trailers['x-total']);
    }

    public function testServerStreamText(): void
    {
        $frame = Envelope::encode(0, (new CountRequest(['count' => 2]))->serializeToString());
        $response = $this->rpc('/api/fixture.v1.EchoService/Count', base64_encode($frame), [
            'Content-Type' => 'application/grpc-web-text+proto',
        ]);
        // Each frame is base64 on its own, so a browser can decode as data arrives.
        $body = self::body($response);
        $decoded = '';
        foreach (preg_split('/(?<==)(?=[^=])/', $body) ?: [] as $piece) {
            $decoded .= base64_decode($piece, true);
        }
        $envelopes = self::envelopes($decoded);
        self::assertCount(3, $envelopes);
        self::assertSame(['0'], Headers::parseTrailerBlock($envelopes[2]->data)['grpc-status']);
    }

    public function testCompression(): void
    {
        $request = Gzip::compress((new CountRequest(['count' => 1]))->serializeToString());
        $response = $this->rpc('/api/fixture.v1.EchoService/Count', Envelope::encode(Envelope::COMPRESSED, $request), [
            'Content-Type' => 'application/grpc-web+proto',
            'Grpc-Encoding' => 'gzip',
            'Grpc-Accept-Encoding' => 'gzip',
        ]);
        $response->assertHeader('grpc-encoding', 'gzip');
        $envelopes = self::envelopes(self::body($response));
        self::assertTrue($envelopes[0]->isCompressed());
        self::assertFalse($envelopes[1]->isCompressed(), 'the trailers frame is never compressed');
    }
}
