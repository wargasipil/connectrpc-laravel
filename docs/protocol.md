# How it works

This page describes what the package does on the wire and inside Laravel.
You don't need it to use the package; it helps when debugging with `curl`,
writing a client in another language, or changing the package.

The protocols themselves are specified elsewhere:
[Connect](https://connectrpc.com/docs/protocol/) and
[gRPC-Web](https://github.com/grpc/grpc/blob/master/doc/PROTOCOL-WEB.md).

## Layers

```
HTTP request
  -> Laravel: global middleware, routing, route middleware (auth, throttle, ...)
  -> ConnectController          route data says which service and method
  -> Server::handle()
       Negotiation              protocol, codec, compression, timeout, GET parameters
       read + decode message    size limits, gzip, proto or JSON
       handler method           resolved from the container: ($request, Context $ctx)
       Responder                unary response, error, or a StreamedResponse
  <- HTTP response
```

`src/Laravel` is the Laravel glue, `src/Server` the protocol logic,
`src/Wire` the byte formats (envelopes, error JSON, gRPC status, gzip,
timeouts, headers), `src/Codec` proto and JSON, `src/Client` the typed client
and `src/Plugin` the code generator.

## Routes

`Connect::service(GreetHandler::class)` reads the generated
`GreetServiceInterface::DESCRIPTOR` constant to find the
`GreetServiceDescriptor` class, which lists the methods: their names, input
and output classes, stream type and idempotency. For each method it adds a
route:

```
POST       {prefix}/greet.v1.GreetService/Greet       uses ConnectController@__invoke
GET|HEAD   {prefix}/greet.v1.GreetService/Greet       (only for NO_SIDE_EFFECTS methods)
```

The route's action holds `connect => [handler, descriptor, method]` as plain
strings, so `route:cache` can store it. The routes drop the CSRF middleware.

At request time `ConnectController` looks the method up in the descriptor
(no reflection) and calls `Server::handle()`.

## Negotiation

| Request | Protocol | Codec | Streaming |
|---|---|---|---|
| `POST`, `Content-Type: application/proto` | Connect | proto | unary |
| `POST`, `Content-Type: application/json` (charset utf-8 allowed) | Connect | json | unary |
| `GET ?connect=v1&encoding=proto&base64=1&message=...` | Connect | proto | unary |
| `GET ?encoding=json&message=...` | Connect | json | unary |
| `POST`, `Content-Type: application/connect+proto` / `+json` | Connect | proto / json | server stream |
| `POST`, `Content-Type: application/grpc-web` / `+proto` / `+json` | gRPC-Web | proto / json | both |
| `POST`, `Content-Type: application/grpc-web-text` / `+proto` | gRPC-Web, base64 body | proto | both |

Anything else gets HTTP 415 with an `Accept-Post` header. A unary content
type on a streaming method (or the other way round) is also 415, as in
connect-go.

Other request headers:

| Header | Meaning |
|---|---|
| `Connect-Protocol-Version: 1` | Optional; any other value is `invalid_argument` |
| `Connect-Timeout-Ms` | Up to 10 digits; becomes the deadline |
| `grpc-timeout` | `<1-8 digits><H\|M\|S\|m\|u\|n>`; becomes the deadline |
| `Content-Encoding` (Connect unary), `Connect-Content-Encoding` (Connect streams), `grpc-encoding` (gRPC-Web) | `gzip` or `identity`; anything else is `unimplemented` |
| `Accept-Encoding`, `Connect-Accept-Encoding`, `grpc-accept-encoding` | Whether the response may be gzipped |

For GET, the query parameters are read from the raw query string:
`message` (the message, URL-encoded, or unpadded URL-safe base64 when
`base64=1`), `encoding` (`proto` or `json`), `compression` (`gzip`) and
`connect` (`v1`; optional).

## Messages

- **proto**: `Message::serializeToString()` and `mergeFromString()` from
  `google/protobuf`.
- **json**: `serializeToJsonString()` and `mergeFromJsonString($json, true)`
  (unknown fields ignored), which follow Protobuf's JSON mapping: camelCase
  names, 64-bit integers as strings, bytes as base64.

Size limits: a message larger than `max_message_size` is refused with
`resource_exhausted` before it is decoded, and gzip decompression stops at
the smaller of `max_message_size` and `max_decompressed_size`.

### Envelopes

Streams (Connect streaming and all gRPC-Web calls) frame each message:

```
+--------+-----------------+------------------+
| flags  | length (uint32, | message bytes    |
| 1 byte | big endian)     | (length bytes)   |
+--------+-----------------+------------------+
```

| Flag | Meaning |
|---|---|
| `0x01` | The message is compressed (with the call's encoding) |
| `0x02` | Connect: end of stream; the data is a JSON end-stream message |
| `0x80` | gRPC-Web: trailers frame; the data is `name: value\r\n` lines |

A request to a unary or server-streaming method must hold exactly one
message envelope; none or more than one is `unimplemented`, a cut-off
envelope `invalid_argument`. A compressed flag without a request encoding is
`internal`, as in connect-go.

## A unary Connect call

```
POST /api/greet.v1.GreetService/Greet
Content-Type: application/json
Connect-Timeout-Ms: 5000

{"name":"Ana"}
```

```
HTTP/1.1 200 OK
Content-Type: application/json
Accept-Encoding: gzip
X-My-Header: from setResponseHeader
Trailer-X-My-Trailer: from setResponseTrailer

{"greeting":"Hello, Ana!"}
```

An error is a JSON body with the HTTP status of its code:

```
HTTP/1.1 404 Not Found
Content-Type: application/json

{"code":"not_found","message":"no such user","details":[{"type":"acme.v1.UserInfo","value":"CgNhbmE"}]}
```

`details[].value` is the detail message's protobuf bytes in unpadded
base64. Error metadata and trailers are sent as headers (trailers with a
`Trailer-` prefix).

Responses of 1 KB or more are gzipped when the client accepts it
(`Content-Encoding: gzip`).

## A Connect server stream

```
POST /api/greet.v1.GreetService/GreetMany
Content-Type: application/connect+proto

[00][00 00 00 07][GreetManyRequest bytes]
```

```
HTTP/1.1 200 OK
Content-Type: application/connect+proto
X-Accel-Buffering: no
Cache-Control: no-cache, no-store

[00][len][GreetResponse]   sent and flushed when the handler yields it
[00][len][GreetResponse]
[02][len]{"metadata":{"x-my-trailer":["value"]}}
```

An error ends the stream: `{"error":{"code":"...","message":"...","details":[...]},"metadata":{...}}`.
The HTTP status is 200 even then; errors before the first message are sent
the same way (an end-stream message right after the headers).

## gRPC-Web

```
POST /api/greet.v1.GreetService/Greet
Content-Type: application/grpc-web+proto
X-Grpc-Web: 1

[00][len][GreetRequest]
```

```
HTTP/1.1 200 OK
Content-Type: application/grpc-web+proto

[00][len][GreetResponse]
[80][len]grpc-status: 0\r\nx-my-trailer: value\r\n
```

- Errors put `grpc-status` (the numeric code), `grpc-message`
  (percent-encoded) and `grpc-status-details-bin` (a base64
  `google.rpc.Status` with the details) in the trailers frame.
- An error before any message is **trailers-only**: no body, the status in
  the HTTP headers.
- For `application/grpc-web-text`, the request body is base64 (several
  padded chunks are accepted), and each response frame is base64-encoded on
  its own, so a browser can decode them as they arrive.
- The HTTP status is always 200; `grpc-status` carries the result.

## Errors thrown by middleware

The package wraps Laravel's exception handler. When an exception (from
`auth`, `throttle`, `can`, or your own middleware) is rendered for a request
whose route is a Connect route, it is mapped to a code like any handler
exception (see the README's table) and written in the call's protocol: an
error JSON for Connect unary, an end-stream message for Connect streams, a
trailers-only response for gRPC-Web. Other routes keep Laravel's HTML or
JSON error pages. Reporting (logging) still goes to your handler.

The routes also make the request "want JSON", so `auth` answers with
`unauthenticated` instead of redirecting to a login page.

## Timeouts

The client's timeout becomes `Context::deadline()`. The server checks it:

- after reading the request (an already passed deadline is
  `deadline_exceeded`),
- when a unary handler returns,
- before each streamed message and at the end of a stream.

PHP cannot interrupt a running handler, so long handlers should check
`$ctx->deadlineExceeded()` themselves.

## The client

`<Service>Client` extends `ConnectClient`. A unary call is one request with
Laravel's HTTP client (`Http::` factory): proto or JSON body,
`Connect-Protocol-Version: 1`, `Connect-Timeout-Ms`, optional gzip. A
`NO_SIDE_EFFECTS` method with `useGet` becomes a GET with the parameters in
the recommended order (`connect`, `base64`, `compression`, `encoding`,
`message`), so HTTP caches see the same URL for the same request.

A server stream is a POST with Guzzle's `stream` option: the body is read
8 KB at a time and messages are yielded as soon as their envelope is
complete. The end-stream message gives the trailers or the error.

Error mapping on the client:

| Situation | Code |
|---|---|
| Connect error JSON | its code; an unknown or missing code: from the HTTP status |
| Other non-200 response | from the HTTP status (Connect spec table) |
| End-stream error without a code | `unknown` |
| Network error | `unavailable` |
| Timeout passed | `deadline_exceeded` |
| Unparsable HTTP response | `unknown` |
| Wrong content type, codec or compression in the response | `unknown` or `internal`, as connect-go |
| Response message bigger than `maxResponseBytes` | `resource_exhausted` |

## The code generator

`protoc-gen-connect-laravel` is a protoc plugin: protoc (or buf) writes a
`CodeGeneratorRequest` to its stdin and reads a `CodeGeneratorResponse` from
its stdout. Composer's `google/protobuf` has the descriptor messages but not
the plugin ones, so the package decodes and encodes those two small messages
itself (`src/Plugin/CodeGeneratorRequest.php`, `CodeGeneratorResponse.php`)
and hands each `FileDescriptorProto` to `google/protobuf`'s own class.

For every service in the files to generate it writes three files in the
folder of the file's message classes:

| File | Content |
|---|---|
| `<Service>Interface.php` | One method per unary and server-streaming method, with comments from the proto |
| `<Service>Descriptor.php` | The service name and a `MethodDescriptor` per method: input and output classes, stream type, idempotency |
| `<Service>Client.php` | A typed method per unary and server-streaming method |

Class names, namespaces and folders follow Google's PHP generator
(protobuf 36): the `php_namespace`, `php_metadata_namespace` and
`php_class_prefix` options, `Package\Name` from `package.name`, nested
messages as `Outer\Inner`, and the `PB` prefix for reserved words (`PBClass`,
`PBList`). The plugin fails with an error when two methods would get the same
PHP name, or a generated class would have the same name as a message.

It supports proto2, proto3 and editions (2023, 2024).
