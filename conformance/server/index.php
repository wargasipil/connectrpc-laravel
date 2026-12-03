<?php

// The conformance server: a small Laravel app that serves the conformance
// service through this package. The launcher runs it with PHP's built-in
// server:
//   php -S 127.0.0.1:<port> conformance/server/index.php
//
// Environment:
//   CONNECT_MAX_MESSAGE_SIZE=n   the receive limit the test runner asks for

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Wargasipil\ConnectRpc\Conformance\ConformanceHandler;
use Wargasipil\ConnectRpc\Laravel\ConnectServiceProvider;
use Wargasipil\ConnectRpc\Laravel\Facades\Connect;

require __DIR__.'/../../vendor/autoload.php';

$base = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'connectrpc-laravel-conformance-app';
foreach (['bootstrap/cache', 'storage/framework/cache/data', 'storage/framework/views', 'storage/logs'] as $dir) {
    if (! is_dir($base.'/'.$dir)) {
        @mkdir($base.'/'.$dir, 0777, true);
    }
}

foreach ([
    'APP_ENV' => 'production',
    'APP_KEY' => 'base64:'.base64_encode(str_repeat('c', 32)),
    'APP_DEBUG' => 'false',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'LOG_CHANNEL' => 'stderr',
    'VIEW_COMPILED_PATH' => $base.'/storage/framework/views',
] as $name => $value) {
    if (getenv($name) === false) {
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}

$app = Application::configure(basePath: $base)
    ->withProviders([ConnectServiceProvider::class])
    ->withRouting(using: static function (): void {
        Connect::service(ConformanceHandler::class);
    })
    ->withMiddleware(static function (Middleware $middleware): void {
    })
    ->withExceptions(static function (Exceptions $exceptions): void {
    })
    ->create();
$app->useStoragePath($base.'/storage');

$app->handleRequest(Request::capture());
