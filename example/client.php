<?php

// Calls the example server with the generated, typed client:
//   php example/client.php http://127.0.0.1:8080/api

declare(strict_types=1);

use Greet\V1\GreetManyRequest;
use Greet\V1\GreetRequest;
use Greet\V1\GreetServiceClient;
use Wargasipil\ConnectRpc\Client\CallOptions;
use Wargasipil\ConnectRpc\Client\ClientOptions;
use Wargasipil\ConnectRpc\ConnectException;

require __DIR__.'/../vendor/autoload.php';

$client = new GreetServiceClient($argv[1] ?? 'http://127.0.0.1:8080/api', new ClientOptions(timeoutMs: 10_000));

// Unary call.
$reply = $client->greet(new GreetRequest(['name' => 'Ana']), new CallOptions(
    onHeader: static function (array $headers): void {
        echo 'x-app-name: ', $headers['x-app-name'][0] ?? '-', "\n";
    },
));
echo $reply->getGreeting(), "\n";

// Errors are ConnectExceptions with a code.
try {
    $client->greet(new GreetRequest(['name' => '']));
} catch (ConnectException $e) {
    echo 'error: ', $e->code()->value, ': ', $e->rawMessage(), "\n";
}

// Server stream: messages are read as they arrive.
$stream = $client->greetMany(new GreetManyRequest(['name' => 'Budi', 'count' => 3]));
foreach ($stream as $message) {
    echo $message->getGreeting(), "\n";
}
echo 'x-greeted: ', $stream->trailers()['x-greeted'][0] ?? '-', "\n";
