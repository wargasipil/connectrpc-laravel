# Changelog

All notable changes to this package are listed here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-12-03

First release.

### Added

- Connect protocol server for Laravel: unary calls over POST, GET for
  methods marked `NO_SIDE_EFFECTS`, and server streaming; protobuf binary
  and JSON; gzip in both directions; `Connect-Timeout-Ms` as a deadline.
- gRPC-Web server on the same routes: `application/grpc-web`, `+proto`,
  `+json` and `grpc-web-text`, with the status in the trailers frame and
  trailers-only responses for early errors; `grpc-timeout`.
- Routing in routes files: `Connect::service(Handler::class)` with
  `middleware()`, `withoutMiddleware()` and `name()`, inside any prefix or
  group. Controller routes, so `route:cache` and `route:list` work. No CSRF
  on Connect routes.
- `Context`: the Laravel request, the user, request headers, the deadline,
  the protocol and codec, response headers and trailers.
- `ConnectException` with all 16 codes, error details and metadata.
  Laravel's exceptions (validation, authentication, authorization, model not
  found, throttling, HTTP exceptions) are mapped to codes, also when route
  middleware throws them. Unexpected exceptions are `internal`, with the
  message shown only in debug mode.
- Limits: largest message (also after decompression) and largest
  decompressed size, in `config/connect.php`.
- Typed client on Laravel's HTTP client: Connect protocol, unary and server
  streaming (read incrementally), proto and JSON, gzip, timeouts, headers,
  response headers and trailers, errors as `ConnectException`.
- `ConnectFake` helpers for `Http::fake()`.
- `protoc-gen-connect-laravel`, a protoc plugin written in PHP: generates
  `<Service>Interface`, `<Service>Descriptor` and `<Service>Client` next to
  the classes of Google's PHP generator, with the same naming rules.
- Tests: PHPUnit (Testbench), Go interop tests with connect-go, and Connect's
  conformance suite for the server and the client.

[Unreleased]: https://github.com/wargasipil/connectrpc-laravel/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/wargasipil/connectrpc-laravel/releases/tag/v0.1.0
