<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Unit;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Server\ExceptionMapper;
use Wargasipil\ConnectRpc\Tests\TestCase;

final class ExceptionMapperTest extends TestCase
{
    public function testLaravelExceptionsGetTheirCodes(): void
    {
        $mapper = new ExceptionMapper();

        $e = $mapper->map(ValidationException::withMessages(['name' => 'Name is required.', 'age' => ['Too young.', 'Not a number.']]));
        self::assertSame(Code::InvalidArgument, $e->code());
        self::assertSame('name: Name is required.; age: Too young.; age: Not a number.', $e->rawMessage());

        $e = $mapper->map((new ModelNotFoundException())->setModel('App\\Models\\Post', [3]));
        self::assertSame(Code::NotFound, $e->code());
        self::assertSame('No query results for model [App\\Models\\Post] 3', $e->rawMessage());

        self::assertSame(Code::Unauthenticated, $mapper->map(new AuthenticationException())->code());
        self::assertSame('Unauthenticated.', $mapper->map(new AuthenticationException())->rawMessage());

        $e = $mapper->map(new AuthorizationException('Not yours.'));
        self::assertSame(Code::PermissionDenied, $e->code());
        self::assertSame('Not yours.', $e->rawMessage());

        $e = $mapper->map(self::denied(404));
        self::assertSame(Code::NotFound, $e->code(), 'a policy that denies "as not found" hides the record');

        $e = $mapper->map(new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => 30]));
        self::assertSame(Code::ResourceExhausted, $e->code());
        self::assertSame(['retry-after' => ['30']], $e->metadata());

        self::assertSame(Code::Unimplemented, $mapper->map(new NotFoundHttpException())->code());
        self::assertSame('Not Found', $mapper->map(new NotFoundHttpException())->rawMessage());
        self::assertSame(Code::Unavailable, $mapper->map(new HttpException(503, 'Back soon.'))->code());
        self::assertSame('Back soon.', $mapper->map(new HttpException(503, 'Back soon.'))->rawMessage());
        self::assertSame(Code::Internal, $mapper->map(new HttpException(400))->code());
        self::assertSame(Code::Unknown, $mapper->map(new HttpException(418))->code());
        self::assertSame(Code::Unauthenticated, $mapper->map(new HttpResponseException(new Response('', 401)))->code());
    }

    public function testConnectExceptionPassesThrough(): void
    {
        $original = new ConnectException(Code::Aborted, 'x');
        self::assertSame($original, (new ExceptionMapper())->map($original));
    }

    public function testUnexpectedExceptionsHideTheirMessageUnlessDebug(): void
    {
        $e = (new ExceptionMapper(false))->map(new \RuntimeException('password=secret'));
        self::assertSame(Code::Internal, $e->code());
        self::assertSame('internal error', $e->rawMessage());

        $e = (new ExceptionMapper(true))->map(new \RuntimeException('password=secret'));
        self::assertSame('RuntimeException: password=secret', $e->rawMessage());
        self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
    }

    public function testOnlyUnexpectedExceptionsAreReported(): void
    {
        self::assertTrue(ExceptionMapper::shouldReport(new \RuntimeException()));
        self::assertFalse(ExceptionMapper::shouldReport(new ConnectException(Code::Internal)));
        self::assertFalse(ExceptionMapper::shouldReport(new NotFoundHttpException()));
        self::assertFalse(ExceptionMapper::shouldReport(ValidationException::withMessages([])));
    }

    private static function denied(int $status): AuthorizationException
    {
        return (new AuthorizationException('Not found.'))->withStatus($status);
    }
}
