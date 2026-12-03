<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Feature;

use Fixture\V1\CountRequest;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Wargasipil\ConnectRpc\Laravel\ConnectExceptionHandler;
use Wargasipil\ConnectRpc\Laravel\Facades\Connect;
use Wargasipil\ConnectRpc\Tests\Fixtures\EchoHandler;
use Wargasipil\ConnectRpc\Tests\TestCase;
use Wargasipil\ConnectRpc\Wire\Envelope;

/**
 * Exceptions thrown by route middleware (auth, throttle, can) come back
 * in the call's protocol, not as Laravel's HTML or JSON pages.
 */
final class MiddlewareErrorsTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        parent::defineRoutes($router);
        $router->prefix('laravel-auth')->group(static function (): void {
            Connect::service(EchoHandler::class)->middleware('auth');
        });
        $router->prefix('can')->group(static function (): void {
            Connect::service(EchoHandler::class)->middleware('can:never');
        });
        $router->post('plain', static fn () => throw new \RuntimeException('plain route'));
    }

    public function testAuthenticationErrorInEachProtocol(): void
    {
        $this->rpc('/secure/fixture.v1.EchoService/Echo', '{}', ['Content-Type' => 'application/json'])
            ->assertStatus(401)
            ->assertExactJson(['code' => 'unauthenticated', 'message' => 'Unauthenticated.']);

        $web = $this->rpc('/secure/fixture.v1.EchoService/Echo', Envelope::encode(0, ''), ['Content-Type' => 'application/grpc-web+proto']);
        $web->assertOk()->assertHeader('grpc-status', '16')->assertHeader('grpc-message', 'Unauthenticated.');
        self::assertSame('', self::body($web));

        $stream = $this->rpc('/secure/fixture.v1.EchoService/Count', Envelope::encode(0, ''), ['Content-Type' => 'application/connect+json']);
        $stream->assertOk()->assertHeader('Content-Type', 'application/connect+json');
        $end = self::envelopes(self::body($stream))[0];
        self::assertTrue($end->isEndStream());
        self::assertSame('unauthenticated', json_decode($end->data, true)['error']['code']);
    }

    public function testUserReachesTheHandler(): void
    {
        $this->rpc('/secure/fixture.v1.EchoService/Echo', '{}', ['Content-Type' => 'application/json', 'X-Test-User' => 'ana'])
            ->assertOk()->assertJson(['user' => 'ana']);

        $stream = $this->rpc('/secure/fixture.v1.EchoService/Count', Envelope::encode(0, (new CountRequest(['count' => 1]))->serializeToString()), [
            'Content-Type' => 'application/connect+proto',
            'X-Test-User' => 'ana',
        ]);
        self::assertCount(2, self::envelopes(self::body($stream)));
    }

    public function testLaravelAuthMiddlewareDoesNotRedirect(): void
    {
        $this->rpc('/laravel-auth/fixture.v1.EchoService/Echo', '{}', ['Content-Type' => 'application/json'])
            ->assertStatus(401)->assertExactJson(['code' => 'unauthenticated', 'message' => 'Unauthenticated.']);

        $this->actingAs(new GenericUser(['id' => 1, 'name' => 'budi']));
        $this->rpc('/laravel-auth/fixture.v1.EchoService/Echo', '{}', ['Content-Type' => 'application/json'])
            ->assertOk()->assertJson(['user' => 'budi']);
    }

    public function testAuthorizationMiddleware(): void
    {
        Gate::define('never', static fn () => false);
        $this->actingAs(new GenericUser(['id' => 1, 'name' => 'budi']));
        $this->rpc('/can/fixture.v1.EchoService/Echo', '{}', ['Content-Type' => 'application/json'])
            ->assertStatus(403)->assertJson(['code' => 'permission_denied', 'message' => 'This action is unauthorized.']);
    }

    public function testThrottleIsResourceExhausted(): void
    {
        $call = fn () => $this->rpc('/limited/fixture.v1.EchoService/Echo', '{}', ['Content-Type' => 'application/json']);
        $call()->assertOk();
        $call()->assertOk();
        $call()->assertStatus(429)
            ->assertJson(['code' => 'resource_exhausted', 'message' => 'Too Many Attempts.'])
            ->assertHeader('Retry-After');

        $web = $this->rpc('/limited/fixture.v1.EchoService/Echo', Envelope::encode(0, ''), ['Content-Type' => 'application/grpc-web+proto']);
        $web->assertHeader('grpc-status', '8');
    }

    public function testOtherRoutesKeepLaravelErrorPages(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(\RuntimeException::class);
        $this->post('/plain');
    }

    public function testTheAppHandlerIsRestoredAfterTheCall(): void
    {
        $before = $this->app->make(ExceptionHandler::class);
        $this->rpc('/secure/fixture.v1.EchoService/Echo', '{}', ['Content-Type' => 'application/json'])->assertStatus(401);
        $after = $this->app->make(ExceptionHandler::class);
        self::assertNotInstanceOf(ConnectExceptionHandler::class, $after);
        self::assertSame($before, $after);

        $this->postJson('/plain')->assertStatus(500)->assertJsonMissing(['code' => 'internal']);
    }

    public function testRoutesAddedLater(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->prefix('later')->group(static function (): void {
            Connect::service(EchoHandler::class)->middleware('auth');
        });
        $this->rpc('/later/fixture.v1.EchoService/Echo', '{}', ['Content-Type' => 'application/json'])->assertStatus(401);
    }
}
