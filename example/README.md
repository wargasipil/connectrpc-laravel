# Example

A Laravel app in miniature that serves `greet.v1.GreetService` and calls it
with the generated client.

```
proto/greet/v1/greet.proto   the service
buf.gen.yaml                 Google's PHP generator + protoc-gen-connect-laravel
gen/                         the generated code (committed)
app/GreetHandler.php         the handler: implements GreetServiceInterface
routes/api.php               Connect::service(GreetHandler::class);
server.php                   boots a tiny Laravel app, for php -S
client.php                   calls the server with GreetServiceClient
```

## Run it

From the package root, after `composer install`:

```sh
php -S 127.0.0.1:8080 example/server.php
```

In another terminal:

```sh
php example/client.php http://127.0.0.1:8080/api
```

```
x-app-name: Greeter
Hello, Ana!
error: invalid_argument: name is required
Hello #1, Budi!
Hello #2, Budi!
Hello #3, Budi!
x-greeted: 3
```

Or with curl:

```sh
curl -X POST http://127.0.0.1:8080/api/greet.v1.GreetService/Greet \
  -H 'Content-Type: application/json' -d '{"name":"curl"}'
# {"greeting":"Hello, curl!"}

curl 'http://127.0.0.1:8080/api/greet.v1.GreetService/Greet?connect=v1&encoding=json&message=%7B%22name%22%3A%22get%22%7D'
# {"greeting":"Hello, get!"}
```

## Regenerate the code

```sh
buf generate example/proto --template example/buf.gen.yaml
```

(`protoc_builtin: php` needs `protoc` on `PATH`.) In your own app the
plugin line is `local: [php, vendor/bin/protoc-gen-connect-laravel]`.

## In a real app

- Put the handler in `app/`, the route in `routes/api.php`.
- Add the generated folder to `autoload.psr-4` in `composer.json`
  (`"Greet\\": "generated/Greet/"`, `"GPBMetadata\\Greet\\": "generated/GPBMetadata/Greet/"`).
- The service provider is discovered automatically; `server.php` is not
  needed.
