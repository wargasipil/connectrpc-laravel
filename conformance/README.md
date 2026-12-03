# Conformance

[Connect's conformance suite](https://github.com/connectrpc/conformance)
checks this package's server and client against the protocol, with
hundreds of test cases.

```sh
bash scripts/conformance.sh          # server and client
bash scripts/conformance.sh server
bash scripts/conformance.sh client
```

## What is tested

| | Config | Features |
|---|---|---|
| Server | `server-config.yaml` | HTTP/1.1, Connect and gRPC-Web, proto and JSON, identity and gzip, unary and server streams, Connect GET, message size limit |
| Client | `client-config.yaml` | HTTP/1.1, Connect, proto and JSON, identity and gzip, unary and server streams, Connect GET, message size limit |

Results (runner v1.0.7):

- Server: 518 of 518 test cases pass.
- Client: 315 pass; 8 are known to fail (`client-known-failing.txt`): the
  `unary/cancel-after-close-send` and `server-stream/cancel-after-close-send`
  cases, in each codec and compression. They ask the client to cancel a
  call a few milliseconds after sending it. PHP's HTTP calls block until the
  server answers, so a call cannot be cancelled from outside; closing a
  server stream while reading it is supported and its test case
  (`server-stream/cancel-after-responses`) passes.

## The pieces

```
proto/                       the conformance protos (Apache-2.0, from connectrpc/conformance v1.0.7)
buf.gen.yaml                 generates gen/ with Google's PHP generator and this package's plugin
gen/                         the generated message classes, ConformanceServiceInterface, ...Client
src/ConformanceHandler.php   the service, answering as each request's "response definition" asks
src/ConformanceClient.php    runs one client test case with ConformanceServiceClient
server/index.php             a small Laravel app serving ConformanceHandler, for php -S
client/client.php            the client program: test cases on stdin, results on stdout
launcher/                    Go: reads the runner's server request, starts php -S on a free
                             loopback port, answers with host and port, stops php when stopped
go.mod                       pins the runner (go tool connectconformance) and the launcher's deps
```

The launcher is in Go because the runner stops the server process with a
signal (or, on Windows, by terminating it); the launcher makes sure the
`php -S` process it started stops too (a process group on Linux and macOS,
a job object on Windows).

## Parallelism

PHP's built-in server handles one request at a time unless
`PHP_CLI_SERVER_WORKERS` is set (Linux and macOS only). The script runs the
server tests one call at a time by default; CI sets
`PHP_CLI_SERVER_WORKERS=8` and `CONFORMANCE_PARALLEL=8`.
