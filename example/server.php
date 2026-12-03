<?php

// A tiny Laravel app serving the example, for PHP's built-in server:
//   php -S 127.0.0.1:8080 example/server.php
//
// In a real app you do not need this file: put the handler in app/, the
// route in routes/api.php, and the package's service provider is found
// automatically.

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Wargasipil\ConnectRpc\Laravel\ConnectServiceProvider;

require __DIR__.'/../vendor/autoload.php';

$base = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'connectrpc-laravel-example';
foreach (['bootstrap/cache', 'storage/framework/views', 'storage/logs'] as $dir) {
    if (! is_dir($base.'/'.$dir)) {
        @mkdir($base.'/'.$dir, 0777, true);
    }
}
foreach ([
    'APP_NAME' => 'Greeter',
    'APP_KEY' => 'base64:'.base64_encode(str_repeat('e', 32)),
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'LOG_CHANNEL' => 'stderr',
    'VIEW_COMPILED_PATH' => $base.'/storage/framework/views',
] as $name => $value) {
    if (getenv($name) === false) {
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
    }
}

$app = Application::configure(basePath: $base)
    ->withProviders([ConnectServiceProvider::class])
    ->withRouting(api: __DIR__.'/routes/api.php')
    ->withMiddleware(static function (Middleware $middleware): void {
    })
    ->withExceptions(static function (Exceptions $exceptions): void {
    })
    ->create();
$app->useStoragePath($base.'/storage');

$app->handleRequest(Request::capture());
