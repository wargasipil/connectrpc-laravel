<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Unit;

use Fixture\V1\ErrorInfo;
use PHPUnit\Framework\TestCase;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\ErrorDetail;
use Wargasipil\ConnectRpc\Wire\ConnectErrorJson;
use Wargasipil\ConnectRpc\Wire\GrpcStatus;
use Wargasipil\ConnectRpc\Wire\Headers;
use Wargasipil\ConnectRpc\Wire\ProtoWire;

final class ErrorsTest extends TestCase
{
    public function testEveryCodeHasGrpcNumberAndHttpStatus(): void
    {
        $expected = [
            'canceled' => [1, 499], 'unknown' => [2, 500], 'invalid_argument' => [3, 400],
            'deadline_exceeded' => [4, 504], 'not_found' => [5, 404], 'already_exists' => [6, 409],
            'permission_denied' => [7, 403], 'resource_exhausted' => [8, 429], 'failed_precondition' => [9, 400],
            'aborted' => [10, 409], 'out_of_range' => [11, 400], 'unimplemented' => [12, 501],
            'internal' => [13, 500], 'unavailable' => [14, 503], 'data_loss' => [15, 500],
            'unauthenticated' => [16, 401],
        ];
        self::assertCount(16, Code::cases());
        foreach (Code::cases() as $code) {
            self::assertSame($expected[$code->value], [$code->grpcCode(), $code->httpStatus()], $code->value);
            self::assertSame($code, Code::fromGrpcCode($code->grpcCode()));
        }
        self::assertSame(Code::Unknown, Code::fromGrpcCode(99));
    }

    public function testHttpStatusToCodeFollowsTheConnectTable(): void
    {
        self::assertSame(Code::Internal, Code::fromHttpStatus(400));
        self::assertSame(Code::Unauthenticated, Code::fromHttpStatus(401));
        self::assertSame(Code::PermissionDenied, Code::fromHttpStatus(403));
        self::assertSame(Code::Unimplemented, Code::fromHttpStatus(404));
        foreach ([429, 502, 503, 504] as $status) {
            self::assertSame(Code::Unavailable, Code::fromHttpStatus($status));
        }
        self::assertSame(Code::Unknown, Code::fromHttpStatus(418));
        self::assertSame(Code::Unknown, Code::fromHttpStatus(500));
    }

    public function testExceptionCarriesDetailsAndMetadata(): void
    {
        $e = new ConnectException(Code::NotFound, 'no user', [new ErrorInfo(['reason' => 'GONE'])], ['X-Meta' => 'a']);
        $e->withMetadata('x-meta', 'b')->withDetail(new ErrorDetail('google.rpc.RetryInfo', "\x0a\x00"));

        self::assertSame(Code::NotFound, $e->code());
        self::assertSame(5, $e->getCode());
        self::assertSame('no user', $e->rawMessage());
        self::assertSame(['x-meta' => ['a', 'b']], $e->metadata());
        self::assertSame(['fixture.v1.ErrorInfo', 'google.rpc.RetryInfo'], array_map(static fn ($d) => $d->type, $e->details()));
        self::assertSame('GONE', $e->findDetail(ErrorInfo::class)?->getReason());
        self::assertTrue($e->details()[0]->is(ErrorInfo::class));
        self::assertFalse($e->details()[1]->is(ErrorInfo::class));
        self::assertNull($e->details()[1]->unpack(), 'google.rpc.RetryInfo is not loaded here');
    }

    public function testConnectErrorJson(): void
    {
        $e = new ConnectException(Code::PermissionDenied, 'no ✓', [new ErrorInfo(['reason' => 'R', 'domain' => 'd'])]);
        $json = ConnectErrorJson::encode($e);
        self::assertSame('{"code":"permission_denied","message":"no ✓","details":[{"type":"fixture.v1.ErrorInfo","value":"CgFSEgFk"}]}', $json);

        $back = ConnectErrorJson::fromArray(json_decode($json, true), ['x' => ['1']]);
        self::assertNotNull($back);
        self::assertSame(Code::PermissionDenied, $back->code());
        self::assertSame('no ✓', $back->rawMessage());
        self::assertSame('R', $back->findDetail(ErrorInfo::class)?->getReason());
        self::assertSame(['x' => ['1']], $back->metadata());

        self::assertSame('{"code":"internal"}', ConnectErrorJson::encode(new ConnectException(Code::Internal)));
        self::assertNull(ConnectErrorJson::fromArray(['message' => 'no code']));
        self::assertSame(Code::Unknown, ConnectErrorJson::fromArray(['code' => 'made_up'])?->code());
    }

    public function testGrpcStatusTrailers(): void
    {
        self::assertSame(['grpc-status' => ['0']], GrpcStatus::trailers(null));

        $e = new ConnectException(Code::Unavailable, "try again 100% \n later", [new ErrorInfo(['reason' => 'BUSY'])], ['x-retry' => '1']);
        $trailers = GrpcStatus::trailers($e);
        self::assertSame(['14'], $trailers['grpc-status']);
        self::assertSame(['try again 100%25 %0A later'], $trailers['grpc-message']);
        self::assertArrayHasKey('grpc-status-details-bin', $trailers);

        $back = GrpcStatus::fromTrailers($trailers + ['x-retry' => ['1']]);
        self::assertNotNull($back);
        self::assertSame(Code::Unavailable, $back->code());
        self::assertSame("try again 100% \n later", $back->rawMessage());
        self::assertSame('BUSY', $back->findDetail(ErrorInfo::class)?->getReason());
        self::assertSame(['x-retry' => ['1']], $back->metadata());

        self::assertNull(GrpcStatus::fromTrailers(['grpc-status' => ['0']]));
        $this->expectException(ConnectException::class);
        GrpcStatus::fromTrailers([]);
    }

    public function testStatusProtoMatchesTheReferenceEncoding(): void
    {
        // google.rpc.Status{code: 5, message: "x", details: [Any{type_url: "type.googleapis.com/a.B", value: "\x01"}]}
        $e = new ConnectException(Code::NotFound, 'x', [new ErrorDetail('a.B', "\x01")]);
        $expected = "\x08\x05\x12\x01x\x1a\x1c\x0a\x17type.googleapis.com/a.B\x12\x01\x01";
        self::assertSame(bin2hex($expected), bin2hex(GrpcStatus::encodeStatus($e)));
    }

    public function testBinaryHeaders(): void
    {
        self::assertSame('AAH+/w', Headers::encodeBinary("\x00\x01\xfe\xff"));
        self::assertSame("\x00\x01\xfe\xff", Headers::decodeBinary('AAH+/w'));
        self::assertSame("\x00\x01\xfe\xff", Headers::decodeBinary('AAH+/w=='));
        self::assertNull(Headers::decodeBinary('not base64!'));
        self::assertTrue(Headers::isBinary('X-Data-Bin'));
        self::assertFalse(Headers::isBinary('x-binary'));
    }

    public function testPercentEncoding(): void
    {
        self::assertSame('plain text', Headers::percentEncode('plain text'));
        self::assertSame('50%25 %E2%9C%93%0D%0A', Headers::percentEncode("50% ✓\r\n"));
        self::assertSame("50% ✓\r\n", Headers::percentDecode('50%25 %E2%9C%93%0D%0A'));
    }

    public function testTrailerBlock(): void
    {
        $block = Headers::formatTrailerBlock(['grpc-status' => ['0'], 'X-Multi' => ['a', 'b']]);
        self::assertSame("grpc-status: 0\r\nx-multi: a\r\nx-multi: b\r\n", $block);
        self::assertSame(['grpc-status' => ['0'], 'x-multi' => ['a', 'b']], Headers::parseTrailerBlock($block));
    }

    public function testProtoWire(): void
    {
        self::assertSame("\x96\x01", ProtoWire::varint(150));
        self::assertSame(10, strlen(ProtoWire::varint(-1)));
        $data = ProtoWire::varintField(1, 300).ProtoWire::bytesField(2, 'hi');
        self::assertSame([[1, 0, 300], [2, 2, 'hi']], ProtoWire::fields($data));
        $this->expectException(\UnexpectedValueException::class);
        ProtoWire::fields("\x12\x05hi");
    }
}
