<?php

declare(strict_types=1);

namespace Example;

use Greet\V1\GreetManyRequest;
use Greet\V1\GreetRequest;
use Greet\V1\GreetResponse;
use Greet\V1\GreetServiceInterface;
use Illuminate\Config\Repository;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\Context;

/**
 * The handler of greet.v1.GreetService. Laravel builds it, so the
 * constructor can ask for any service of the container.
 */
final class GreetHandler implements GreetServiceInterface
{
    public function __construct(private readonly Repository $config)
    {
    }

    public function greet(GreetRequest $request, Context $ctx): GreetResponse
    {
        $name = trim($request->getName());
        if ($name === '') {
            throw new ConnectException(Code::InvalidArgument, 'name is required');
        }
        $ctx->setResponseHeader('x-app-name', $this->config->string('app.name', 'example'));

        return new GreetResponse(['greeting' => "Hello, {$name}!"]);
    }

    public function greetMany(GreetManyRequest $request, Context $ctx): iterable
    {
        $count = $request->getCount();
        if ($count < 1 || $count > 10) {
            throw new ConnectException(Code::InvalidArgument, 'count must be between 1 and 10');
        }
        for ($i = 1; $i <= $count; $i++) {
            if ($i > 1) {
                usleep(500_000);
            }
            yield new GreetResponse(['greeting' => "Hello #{$i}, {$request->getName()}!"]);
        }
        $ctx->setResponseTrailer('x-greeted', (string) $count);
    }
}
