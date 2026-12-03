<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Unit;

use Fixture\V1\EchoRequest;
use PHPUnit\Framework\TestCase;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\Codec\Codecs;
use Wargasipil\ConnectRpc\Codec\JsonCodec;
use Wargasipil\ConnectRpc\Codec\ProtoCodec;
use Wargasipil\ConnectRpc\ConnectException;

final class CodecTest extends TestCase
{
    public function testProtoRoundTrip(): void
    {
        $codec = new ProtoCodec();
        $message = new EchoRequest(['text' => 'hi', 'number' => -5, 'blob' => "\x00\xff", 'tags' => ['a']]);
        $back = $codec->decode($codec->encode($message), EchoRequest::class);
        self::assertSame('hi', $back->getText());
        self::assertSame(-5, (int) $back->getNumber());
        self::assertSame("\x00\xff", $back->getBlob());
        self::assertSame('', $codec->encode(new EchoRequest()));
        self::assertSame('', $codec->decode('', EchoRequest::class)->getText());
    }

    public function testJsonUsesProtojsonNames(): void
    {
        $codec = new JsonCodec();
        $json = $codec->encode(new EchoRequest(['text' => 'hi', 'number' => 1 << 40, 'delay_ms' => 3]));
        self::assertSame(['text' => 'hi', 'number' => '1099511627776', 'delayMs' => 3], json_decode($json, true));
        self::assertSame('{}', $codec->encode(new EchoRequest()));
    }

    public function testJsonIgnoresUnknownFieldsAndAcceptsProtoNames(): void
    {
        $codec = new JsonCodec();
        $message = $codec->decode('{"text":"x","somethingNew":{"a":1},"delay_ms":7}', EchoRequest::class);
        self::assertSame('x', $message->getText());
        self::assertSame(7, $message->getDelayMs());
    }

    public function testBadInputIsInvalidArgument(): void
    {
        foreach ([[new JsonCodec(), ''], [new JsonCodec(), '{not json'], [new JsonCodec(), '{"number":"abc"}'], [new ProtoCodec(), "\x0a\x05ab"]] as [$codec, $data]) {
            try {
                $codec->decode($data, EchoRequest::class);
                self::fail('expected an error for '.bin2hex($data));
            } catch (ConnectException $e) {
                self::assertSame(Code::InvalidArgument, $e->code());
                self::assertStringContainsString('unmarshal into Fixture\\V1\\EchoRequest', $e->getMessage());
            }
        }
    }

    public function testLookup(): void
    {
        self::assertInstanceOf(ProtoCodec::class, Codecs::get('proto'));
        self::assertInstanceOf(JsonCodec::class, Codecs::get('JSON'));
        self::assertInstanceOf(JsonCodec::class, Codecs::get('json; charset=utf-8'));
        self::assertNull(Codecs::get('xml'));
    }
}
