<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Tests\Fixtures;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A stand-in for auth middleware that needs no database: the request is
 * "logged in" as the user named in the x-test-user header.
 */
final class TestAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->headers->get('x-test-user');
        if ($name === null || $name === '') {
            throw new AuthenticationException('Unauthenticated.');
        }
        $user = new GenericUser(['id' => 1, 'name' => $name]);
        $request->setUserResolver(static fn () => $user);

        return $next($request);
    }
}
