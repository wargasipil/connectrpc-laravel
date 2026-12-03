<?php

declare(strict_types=1);

namespace Wargasipil\ConnectRpc\Testing;

use Google\Protobuf\Internal\Message;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Wargasipil\ConnectRpc\Code;
use Wargasipil\ConnectRpc\ConnectException;
use Wargasipil\ConnectRpc\ErrorDetail;
use Wargasipil\ConnectRpc\Wire\ConnectErrorJson;
use Wargasipil\ConnectRpc\Wire\Envelope;

/**
 * Fake Connect responses for `Http::fake()`, to test code that uses a
 * generated client without a server:
 *
 *     Http::fake([
 *         '*\/greet.v1.GreetService/Greet' => ConnectFake::response(new GreetResponse(['greeting' => 'Hi'])),
 *         '*\/greet.v1.GreetService/Fail' => ConnectFake::error(Code::NotFound, 'no such user'),
 *     ]);
 */
final class ConnectFake
{
    /**
     * A successful unary response.
     *
     * @param string                             $codec    "proto" or "json": the codec your client uses
     * @param array<string, string|list<string>> $headers
     * @param array<string, string|list<string>> $trailers
     */
    public static function response(Message $message, string $codec = 'proto', array $headers = [], array $trailers = []): PromiseInterface
    {
        foreach ($trailers as $name => $values) {
            $headers['trailer-'.$name] = $values;
        }
        $headers['Content-Type'] = 'application/'.$codec;

        return Factory::response(
            $codec === 'json' ? $message->serializeToJsonString() : $message->serializeToString(),
            200,
            $headers,
        );
    }

    /**
     * A unary error response.
     *
     * @param list<ErrorDetail|Message>          $details
     * @param array<string, string|list<string>> $headers
     */
    public static function error(Code $code, string $message = '', array $details = [], array $headers = []): PromiseInterface
    {
        $headers['Content-Type'] = 'application/json';

        return Factory::response(
            ConnectErrorJson::encode(new ConnectException($code, $message, $details)),
            $code->httpStatus(),
            $headers,
        );
    }

    /**
     * A server-streaming response: the messages, then the end of the
     * stream with trailers and, optionally, an error.
     *
     * @param list<Message>                      $messages
     * @param array<string, string|list<string>> $trailers
     * @param array<string, string|list<string>> $headers
     */
    public static function stream(
        array $messages,
        ?ConnectException $error = null,
        array $trailers = [],
        string $codec = 'proto',
        array $headers = [],
    ): PromiseInterface {
        $body = '';
        foreach ($messages as $message) {
            $body .= Envelope::encode(0, $codec === 'json' ? $message->serializeToJsonString() : $message->serializeToString());
        }
        $end = [];
        if ($error !== null) {
            $end['error'] = ConnectErrorJson::toArray($error);
        }
        foreach ($trailers as $name => $values) {
            $end['metadata'][strtolower($name)] = (array) $values;
        }
        $body .= Envelope::encode(Envelope::END_STREAM, $end === [] ? '{}' : ConnectErrorJson::json($end));
        $headers['Content-Type'] = 'application/connect+'.$codec;

        return Factory::response($body, 200, $headers);
    }
}
