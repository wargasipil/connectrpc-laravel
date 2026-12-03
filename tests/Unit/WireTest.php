<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Wire\Envelope;
use Wargasipil\ConnectRpc\Wire\EnvelopeReader;
use Wargasipil\ConnectRpc\Wire\Gzip;
use Wargasipil\ConnectRpc\Wire\Timeout;

final class WireTest extends TestCase
{
    public function testEnvelopeRoundTrip(): void
    {
        $bytes = Envelope::encode(0, 'abc').Envelope::encode(Envelope::COMPRESSED, '').Envelope::encode(Envelope::END_STREAM, '{}');
        self::assertSame("\x00\x00\x00\x00\x03abc", substr($bytes, 0, 8));

        $envelopes = Envelope::decodeAll($bytes);
        self::assertCount(3, $envelopes);
        self::assertSame('abc', $envelopes[0]->data);
        self::assertFalse($envelopes[0]->isCompressed());
        self::assertTrue($envelopes[1]->isCompressed());
        self::assertSame('', $envelopes[1]->data);
        self::assertTrue($envelopes[2]->isEndStream());
        self::assertFalse($envelopes[2]->isTrailer());
        self::assertTrue((new Envelope(Envelope::TRAILER, ''))->isTrailer());
    }

    public function testCutOffEnvelopeIsInvalidArgument(): void
    {
        $this->expectConnectError(Code::InvalidArgument, static fn () => Envelope::decodeAll("\x00\x00\x00\x00\x05ab"));
    }

    public function testCutOffHeaderIsInvalidArgument(): void
    {
        $this->expectConnectError(Code::InvalidArgument, static fn () => Envelope::decodeAll("\x00\x00\x00"));
    }

    public function testEnvelopeOverLimitIsResourceExhausted(): void
    {
        $this->expectConnectError(Code::ResourceExhausted, static fn () => Envelope::decodeAll(Envelope::encode(0, str_repeat('x', 11)), 10));
        self::assertCount(1, Envelope::decodeAll(Envelope::encode(0, str_repeat('x', 10)), 10));
    }

    public function testReaderTakesBytesInPieces(): void
    {
        $bytes = Envelope::encode(0, 'first').Envelope::encode(0, 'second');
        $reader = new EnvelopeReader();
        $seen = [];
        foreach (str_split($bytes, 3) as $piece) {
            $reader->push($piece);
            while (($envelope = $reader->next()) !== null) {
                $seen[] = $envelope->data;
            }
        }
        self::assertSame(['first', 'second'], $seen);
        self::assertSame(0, $reader->buffered());
    }

    public function testGzipRoundTrip(): void
    {
        $data = str_repeat('hello gzip ', 200);
        self::assertTrue(Gzip::available());
        self::assertSame($data, Gzip::decompress(Gzip::compress($data)));
        self::assertSame('', Gzip::decompress(''));
    }

    public function testGzipBombStopsAtTheLimit(): void
    {
        $bomb = Gzip::compress(str_repeat("\0", 8 * 1024 * 1024));
        self::assertLessThan(20_000, strlen($bomb));
        $this->expectConnectError(Code::ResourceExhausted, static fn () => Gzip::decompress($bomb, 1024 * 1024));
    }

    public function testGzipRejectsGarbageAndCutOffData(): void
    {
        $this->expectConnectError(Code::InvalidArgument, static fn () => Gzip::decompress('not gzip at all'));
        $compressed = Gzip::compress(str_repeat('abc', 1000));
        $this->expectConnectError(Code::InvalidArgument, static fn () => Gzip::decompress(substr($compressed, 0, 20)));
    }

    /**
     * @return array<string, array{0: ?string, 1: ?int}>
     */
    public static function connectTimeouts(): array
    {
        return [
            'absent' => [null, null],
            'empty' => ['', null],
            'zero' => ['0', 0],
            'one second' => ['1000', 1000],
            'ten digits' => ['9999999999', 9_999_999_999],
        ];
    }

    #[DataProvider('connectTimeouts')]
    public function testConnectTimeout(?string $header, ?int $ms): void
    {
        self::assertSame($ms, Timeout::parseConnect($header));
    }

    public function testConnectTimeoutErrors(): void
    {
        $this->expectConnectError(Code::InvalidArgument, static fn () => Timeout::parseConnect('12345678901'));
        $this->expectConnectError(Code::InvalidArgument, static fn () => Timeout::parseConnect('-5'));
        $this->expectConnectError(Code::InvalidArgument, static fn () => Timeout::parseConnect('1.5'));
    }

    /**
     * @return array<string, array{0: string, 1: ?int}>
     */
    public static function grpcTimeouts(): array
    {
        return [
            'hours' => ['2H', 7_200_000],
            'minutes' => ['3M', 180_000],
            'seconds' => ['5S', 5_000],
            'milliseconds' => ['250m', 250],
            'microseconds round up' => ['1500u', 2],
            'nanoseconds round up' => ['1n', 1],
            'zero' => ['0m', 0],
            'eight digits' => ['99999999S', 99_999_999_000],
        ];
    }

    #[DataProvider('grpcTimeouts')]
    public function testGrpcTimeout(string $header, ?int $ms): void
    {
        self::assertSame($ms, Timeout::parseGrpc($header));
    }

    public function testGrpcTimeoutErrors(): void
    {
        $this->expectConnectError(Code::InvalidArgument, static fn () => Timeout::parseGrpc('123456789S'));
        $this->expectConnectError(Code::InvalidArgument, static fn () => Timeout::parseGrpc('10'));
        $this->expectConnectError(Code::InvalidArgument, static fn () => Timeout::parseGrpc('10x'));
        self::assertNull(Timeout::parseGrpc(null));
    }

    public function testTimeoutEncoding(): void
    {
        self::assertSame('1500', Timeout::encodeConnect(1500));
        self::assertSame('0', Timeout::encodeConnect(-3));
        self::assertSame('1500m', Timeout::encodeGrpc(1500));
        self::assertSame('100000S', Timeout::encodeGrpc(100_000_000));
        self::assertSame(1500, Timeout::parseGrpc(Timeout::encodeGrpc(1500)));
    }

    /**
     * @param \Closure(): mixed $call
     */
    private function expectConnectError(Code $code, \Closure $call): void
    {
        try {
            $call();
        } catch (ConnectException $e) {
            self::assertSame($code, $e->code(), $e->getMessage());

            return;
        }
        self::fail('expected a '.$code->value.' error');
    }
}
