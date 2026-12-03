# Development

## Layout

```
src/                      the package (namespace Wargasipil\ConnectRpc)
  Code.php, ConnectException.php, ErrorDetail.php, Context.php, Protocol.php
  Descriptor/             ServiceDescriptor, MethodDescriptor, StreamType, Idempotency
  Codec/                  proto and JSON codecs
  Wire/                   byte formats: envelopes, Connect error JSON, gRPC status,
                          gzip with limits, timeouts, headers, a small protobuf writer/reader
  Server/                 Negotiation (protocol, codec, compression, GET), Server,
                          Responder (unary, errors, StreamedResponse), ExceptionMapper
  Laravel/                service provider, Connect facade, route registration,
                          ConnectController, the exception handler decorator
  Client/                 ConnectClient (base of generated clients), options, ServerStream
  Plugin/                 protoc-gen-connect-laravel: naming rules, request/response, generator
  Testing/                ConnectFake for Http::fake()
bin/protoc-gen-connect-laravel   the plugin's entry point (a Composer bin)
config/connect.php        the publishable config
tests/                    PHPUnit
  Unit/                   wire formats, codecs, errors, exception mapping
  Feature/                Connect, gRPC-Web, routing, middleware errors, client (fake and real HTTP)
  Plugin/                 the plugin against golden files (golden/, fixtures/, proto/)
  Fixtures/               the test service (EchoHandler), routes, and its generated code (gen/)
  Server/                 the test app for `php -S`, used by the HTTP tests and interop
  proto/                  fixture.proto and its buf.gen.yaml
interop/                  Go module: connect-go clients against the PHP server, and the
                          PHP client against a connect-go server
conformance/              Connect's conformance suite: configs, known failures, the
                          server app, the client program, a Go launcher for the server
example/                  a proto, its generated code, a handler, routes, a client script
docs/                     protocol.md (how it works), design.md (why)
scripts/                  generate.sh, conformance.sh
```

## Scripts

| Command | |
|---|---|
| `composer test` | PHPUnit: unit, feature and plugin suites. The HTTP tests start `php -S` on 127.0.0.1. |
| `composer analyse` | PHPStan, level 9, as PHP 8.2 (`phpstan.neon.dist`). |
| `composer check` | Both. |
| `composer generate` | Regenerates all generated code and the plugin's test fixtures (needs `buf`, `protoc`, `protoc-gen-go`, `protoc-gen-connect-go`). |
| `cd interop && go test -timeout 10m ./...` | The Go interop tests (needs Go and PHP). |
| `bash scripts/conformance.sh [server\|client]` | Connect's conformance suite (needs Go and PHP). |

Generated code is committed, so the tests never need `protoc`.

## The plugin's golden files

`tests/Plugin/PluginTest.php` runs the plugin on
`tests/Plugin/fixtures/descriptors.pb` (the test protos as protoc compiled
them) and compares the output with `tests/Plugin/golden/` and
`tests/Fixtures/gen/`. It also checks that every class the plugin refers to
is one `protoc --php_out` wrote (`fixtures/protoc-php-files.txt`).

After a deliberate change to the generated code:

```sh
UPDATE_GOLDEN=1 vendor/bin/phpunit --filter PluginTest
composer generate          # also refreshes the example, conformance and test code
```

and review the diff.

## Interop tests

`interop/` is a Go module. `main_test.go` starts the test app
(`tests/Server/index.php`) with `php -S 127.0.0.1:<free port>`;
`server_test.go` calls it with connect-go in several variants (Connect
proto, Connect JSON, gRPC-Web proto and JSON, GET, gzip);
`client_test.go` starts a connect-go server on loopback and runs
`interop/php/client.php` against it. Set `INTEROP_VERBOSE=1` to see the PHP
client's output.

## Conformance

`scripts/conformance.sh` builds Connect's runner (version pinned in
`conformance/go.mod`) and `conformance/launcher`, then runs:

- **server mode**: the runner starts the launcher, which starts
  `php -S 127.0.0.1:<port> conformance/server/index.php` (a small Laravel app
  serving `conformance/src/ConformanceHandler.php`), and sends the test cases
  with its reference clients. Config: `conformance/server-config.yaml`.
- **client mode**: the runner starts `php conformance/client/client.php` and
  sends it test cases, which it runs with the generated
  `ConformanceServiceClient` against the reference server. Config:
  `conformance/client-config.yaml`; known failures:
  `conformance/client-known-failing.txt`.

PHP's built-in server serves one request at a time unless
`PHP_CLI_SERVER_WORKERS` is set, which works on Linux and macOS only. CI
sets it to 8 with `CONFORMANCE_PARALLEL=8`. On Windows run with the
defaults (one call at a time); a full run takes a few minutes.

See [conformance/README.md](conformance/README.md).

## Code style

- `declare(strict_types=1);`, final classes, readonly properties, PHP 8.2
  syntax at most.
- Comments and docs in plain, simple English.
- Classes not meant for apps are marked `@internal`.
- Line endings are LF (`.gitattributes`).

## Releasing

Packagist reads versions from git tags.

1. Move the `Unreleased` notes in `CHANGELOG.md` under the new version and
   update the links at the bottom.
2. Make sure CI is green on `main`.
3. Tag and push:

   ```sh
   git tag v0.1.0
   git push origin v0.1.0
   ```

4. The first time, submit the repository URL on
   [packagist.org](https://packagist.org/packages/submit) and enable the
   GitHub hook (or Packagist's GitHub app) so new tags are picked up
   automatically.

`composer.json` has no `version` field on purpose: the tag is the version.
