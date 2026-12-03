<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Feature;

use Fixture\V1\CountRequest;
use Fixture\V1\EchoRequest;
use Fixture\V1\EchoServiceClient;
use Fixture\V1\ErrorInfo;
use Fixture\V1\FailRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Wargasipil\ConnectRpc\Client\CallOptions;
use Wargasipil\ConnectRpc\Client\ClientOptions;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Tests\Support\PhpServer;

/**
 * The typed client against the package's own server, over real HTTP: the
 * test app runs under `php -S 127.0.0.1:<port>`.
 */
#[Group('http')]
final class ClientServerTest extends TestCase
{
    private static ?PhpServer $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$server = new PhpServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    private function client(string $prefix = '/api', ClientOptions $options = new ClientOptions()): EchoServiceClient
    {
        self::assertNotNull(self::$server);

        return new EchoServiceClient(self::$server->url.$prefix, $options);
    }

    public function testUnaryInBothCodecs(): void
    {
        foreach (['proto', 'json'] as $codec) {
            $headers = [];
            $trailers = [];
            $reply = $this->client(options: new ClientOptions(codec: $codec))->echo(
                new EchoRequest(['text' => 'héllo', 'number' => 1 << 40, 'blob' => "\x00\xff"]),
                new CallOptions(
                    headers: ['x-test-data-bin' => "\x01\x02"],
                    onHeader: function (array $h) use (&$headers): void {
                        $headers = $h;
                    },
                    onTrailer: function (array $t) use (&$trailers): void {
                        $trailers = $t;
                    },
                ),
            );
            self::assertSame('héllo', $reply->getText());
            self::assertSame(1 << 40, (int) $reply->getNumber());
            self::assertSame("\x00\xff", $reply->getBlob());
            self::assertSame($codec, $reply->getCodec());
            self::assertSame('0102', $reply->getTestHeaders()['x-test-data-bin']);
            self::assertSame(['done'], $trailers['x-echo-trailer']);
            self::assertSame(['AAH+/w'], $headers['x-echo-bin']);
        }
    }

    public function testGet(): void
    {
        $reply = $this->client(options: new ClientOptions(useGet: true))->get(new EchoRequest(['text' => "\n x \n"]));
        self::assertSame('GET', $reply->getHttpMethod());
        self::assertSame("\n x \n", $reply->getText());
    }

    public function testErrors(): void
    {
        try {
            $this->client()->fail(new FailRequest(['code' => 'out_of_range', 'message' => 'too far', 'with_detail' => true]));
            self::fail('expected an error');
        } catch (ConnectException $e) {
            self::assertSame(Code::OutOfRange, $e->code());
            self::assertSame('too far', $e->rawMessage());
            self::assertSame('TEST_REASON', $e->findDetail(ErrorInfo::class)?->getReason());
            self::assertSame(['meta-value'], $e->metadata()['x-error-meta']);
        }

        try {
            $this->client('/secure')->echo(new EchoRequest());
            self::fail('expected an error');
        } catch (ConnectException $e) {
            self::assertSame(Code::Unauthenticated, $e->code());
        }
        self::assertSame('ana', $this->client('/secure', new ClientOptions(headers: ['x-test-user' => 'ana']))->echo(new EchoRequest())->getUser());
    }

    public function testTimeout(): void
    {
        $reply = $this->client()->echo(new EchoRequest(), new CallOptions(timeoutMs: 8000));
        self::assertGreaterThan(0, (int) $reply->getTimeoutMs());
        self::assertLessThanOrEqual(8000, (int) $reply->getTimeoutMs());

        try {
            $this->client()->echo(new EchoRequest(['delay_ms' => 1500]), new CallOptions(timeoutMs: 300));
            self::fail('expected deadline_exceeded');
        } catch (ConnectException $e) {
            self::assertSame(Code::DeadlineExceeded, $e->code());
        }
        usleep(1_400_000); // php -S on Windows serves one request at a time
    }

    public function testGzip(): void
    {
        $big = str_repeat('zip me ', 1000);
        $reply = $this->client(options: new ClientOptions(gzipRequests: true))->echo(new EchoRequest(['text' => $big]));
        self::assertSame($big, $reply->getText());
    }

    public function testStreamIsReadAsItArrives(): void
    {
        $started = microtime(true);
        $stream = $this->client()->count(new CountRequest(['count' => 3, 'delay_ms' => 400]));
        $arrivals = [];
        foreach ($stream as $message) {
            $arrivals[$message->getNumber()] = microtime(true) - $started;
        }
        self::assertSame([1, 2, 3], array_keys($arrivals));
        self::assertSame(['3'], $stream->headers()['x-count']);
        self::assertSame(['3'], $stream->trailers()['x-total']);
        // The first message is read long before the last one was sent.
        self::assertLessThan($arrivals[3] - 0.5, $arrivals[1]);
    }

    public function testStreamError(): void
    {
        $numbers = [];
        try {
            foreach ($this->client(options: new ClientOptions(codec: 'json'))->count(new CountRequest(['count' => 2, 'fail_code' => 'aborted', 'fail_message' => 'stop'])) as $m) {
                $numbers[] = $m->getNumber();
            }
            self::fail('expected an error');
        } catch (ConnectException $e) {
            self::assertSame(Code::Aborted, $e->code());
            self::assertSame('stop', $e->rawMessage());
            self::assertSame('COUNT_FAILED', $e->findDetail(ErrorInfo::class)?->getReason());
        }
        self::assertSame([1, 2], $numbers);
    }

    public function testStreamTimeout(): void
    {
        $numbers = [];
        try {
            $stream = $this->client()->count(new CountRequest(['count' => 5, 'delay_ms' => 300]), new CallOptions(timeoutMs: 700));
            foreach ($stream as $m) {
                $numbers[] = $m->getNumber();
            }
            self::fail('expected deadline_exceeded');
        } catch (ConnectException $e) {
            self::assertSame(Code::DeadlineExceeded, $e->code());
        }
        self::assertLessThan(5, count($numbers));
        usleep(1_200_000);
    }
}
