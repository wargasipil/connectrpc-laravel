<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Feature;

use Fixture\V1\CountRequest;
use Fixture\V1\CountResponse;
use Fixture\V1\ErrorInfo;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Wargasipil\ConnectRpc\Tests\TestCase;
use Wargasipil\ConnectRpc\Wire\ConnectErrorJson;
use Wargasipil\ConnectRpc\Wire\Envelope;
use Wargasipil\ConnectRpc\Wire\Gzip;

/**
 * Server streaming in the Connect protocol: enveloped messages, then the
 * end-of-stream message with trailers or the error.
 */
final class ConnectStreamTest extends TestCase
{
    private const COUNT = '/api/fixture.v1.EchoService/Count';

    public function testStreamOfProtoMessages(): void
    {
        $response = $this->rpc(self::COUNT, Envelope::encode(0, (new CountRequest(['count' => 3]))->serializeToString()), [
            'Content-Type' => 'application/connect+proto',
        ]);
        $response->assertOk();
        self::assertInstanceOf(StreamedResponse::class, $response->baseResponse);
        $response->assertHeader('Content-Type', 'application/connect+proto');
        $response->assertHeader('x-count', '3');
        $response->assertHeader('X-Accel-Buffering', 'no');
        $response->assertHeader('connect-accept-encoding', 'gzip');

        $envelopes = self::envelopes(self::body($response));
        self::assertCount(4, $envelopes);
        foreach ([1, 2, 3] as $i => $number) {
            $message = new CountResponse();
            $message->mergeFromString($envelopes[$i]->data);
            self::assertSame($number, $message->getNumber());
            self::assertFalse($envelopes[$i]->isEndStream());
        }
        self::assertTrue($envelopes[3]->isEndStream());
        self::assertSame(['metadata' => ['x-total' => ['3']]], json_decode($envelopes[3]->data, true));
    }

    public function testStreamOfJsonMessages(): void
    {
        $response = $this->rpc(self::COUNT, Envelope::encode(0, '{"count":2}'), ['Content-Type' => 'application/connect+json']);
        $envelopes = self::envelopes(self::body($response));
        self::assertCount(3, $envelopes);
        self::assertSame(1, json_decode($envelopes[0]->data, true)['number']);
        self::assertSame(2, json_decode($envelopes[1]->data, true)['number']);
    }

    public function testErrorAfterMessages(): void
    {
        $request = new CountRequest(['count' => 2, 'fail_code' => 'data_loss', 'fail_message' => 'lost']);
        $response = $this->rpc(self::COUNT, Envelope::encode(0, $request->serializeToString()), ['Content-Type' => 'application/connect+proto']);
        $response->assertOk();
        $envelopes = self::envelopes(self::body($response));
        self::assertCount(3, $envelopes);
        $end = json_decode($envelopes[2]->data, true);
        self::assertSame(['x-total' => ['2']], $end['metadata']);
        $error = ConnectErrorJson::fromArray($end['error']);
        self::assertSame('data_loss', $error?->code()->value);
        self::assertSame('lost', $error?->rawMessage());
        self::assertSame('COUNT_FAILED', $error?->findDetail(ErrorInfo::class)?->getReason());
    }

    public function testErrorBeforeTheFirstMessage(): void
    {
        $request = new CountRequest(['count' => 2, 'fail_code' => 'early']);
        $response = $this->rpc(self::COUNT, Envelope::encode(0, $request->serializeToString()), ['Content-Type' => 'application/connect+proto']);
        $response->assertOk();
        $response->assertHeader('x-count', '2');
        $envelopes = self::envelopes(self::body($response));
        self::assertCount(1, $envelopes);
        self::assertSame('failed_precondition', json_decode($envelopes[0]->data, true)['error']['code']);
    }

    public function testCompressedRequestAndResponseMessages(): void
    {
        $request = Gzip::compress((new CountRequest(['count' => 2]))->serializeToString());
        $response = $this->rpc(self::COUNT, Envelope::encode(Envelope::COMPRESSED, $request), [
            'Content-Type' => 'application/connect+proto',
            'Connect-Content-Encoding' => 'gzip',
            'Connect-Accept-Encoding' => 'gzip',
        ]);
        $response->assertOk();
        $response->assertHeader('connect-content-encoding', 'gzip');
        $envelopes = self::envelopes(self::body($response));
        self::assertTrue($envelopes[0]->isCompressed(), 'the 2 KB messages are compressed');
        $message = new CountResponse();
        $message->mergeFromString(Gzip::decompress($envelopes[0]->data));
        self::assertSame(1, $message->getNumber());
    }

    public function testCompressedFlagWithoutEncodingIsAnError(): void
    {
        $response = $this->rpc(self::COUNT, Envelope::encode(Envelope::COMPRESSED, 'x'), ['Content-Type' => 'application/connect+proto']);
        $end = self::envelopes(self::body($response))[0];
        self::assertSame('internal', json_decode($end->data, true)['error']['code']);
    }

    public function testCardinalityViolations(): void
    {
        $none = $this->rpc(self::COUNT, '', ['Content-Type' => 'application/connect+proto']);
        self::assertSame('unimplemented', json_decode(self::envelopes(self::body($none))[0]->data, true)['error']['code']);

        $two = $this->rpc(self::COUNT, Envelope::encode(0, '').Envelope::encode(0, ''), ['Content-Type' => 'application/connect+proto']);
        self::assertSame('unimplemented', json_decode(self::envelopes(self::body($two))[0]->data, true)['error']['code']);

        $cut = $this->rpc(self::COUNT, "\x00\x00\x00\x00\x09ab", ['Content-Type' => 'application/connect+proto']);
        self::assertSame('invalid_argument', json_decode(self::envelopes(self::body($cut))[0]->data, true)['error']['code']);
    }

    public function testDeadlinePassedMidStream(): void
    {
        $request = new CountRequest(['count' => 5, 'delay_ms' => 40]);
        $response = $this->rpc(self::COUNT, Envelope::encode(0, $request->serializeToString()), [
            'Content-Type' => 'application/connect+proto',
            'Connect-Timeout-Ms' => '100',
        ]);
        $envelopes = self::envelopes(self::body($response));
        $end = array_pop($envelopes);
        self::assertNotNull($end);
        self::assertTrue($end->isEndStream());
        self::assertSame('deadline_exceeded', json_decode($end->data, true)['error']['code']);
        self::assertLessThan(5, count($envelopes));
    }
}
