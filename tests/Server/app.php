<?php

// Boots a small Laravel app with the test routes, for running the package
// over real HTTP: php -S 127.0.0.1:8080 tests/Server/index.php
//
// Environment:
//   CONNECT_TEST_DEBUG=1           show real messages of unexpected exceptions
//   CONNECT_MAX_MESSAGE_SIZE=n     limits, as in config/connect.php
//   CONNECT_MAX_DECOMPRESSED_SIZE=n

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Wargasipil\ConnectRpc\Laravel\ConnectServiceProvider;

require __DIR__.'/../../vendor/autoload.php';

// The app keeps its caches and logs outside the package.
$base = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'connectrpc-laravel-test-app';
foreach (['bootstrap/cache', 'storage/framework/cache/data', 'storage/framework/views', 'storage/logs'] as $dir) {
    if (! is_dir($base.'/'.$dir)) {
        @mkdir($base.'/'.$dir, 0777, true);
    }
}

foreach ([
    'APP_ENV' => 'testing',
    'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
    'APP_DEBUG' => getenv('CONNECT_TEST_DEBUG') === '1' ? 'true' : 'false',
    'CACHE_STORE' => 'file',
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
        require __DIR__.'/../Fixtures/routes.php';
    })
    ->withMiddleware(static function (Middleware $middleware): void {
    })
    ->withExceptions(static function (Exceptions $exceptions): void {
    })
    ->create();
$app->useStoragePath($base.'/storage');

return $app;
