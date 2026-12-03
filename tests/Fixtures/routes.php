<?php

// Routes of the test app: used by the PHPUnit tests (through Testbench)
// and by tests/Server/index.php, the app the interop tests run with php -S.

use Illuminate\Support\Facades\Route;
use Wargasipil\ConnectRpc\Laravel\Facades\Connect;
use Wargasipil\ConnectRpc\Tests\Fixtures\EchoHandler;
use Wargasipil\ConnectRpc\Tests\Fixtures\TestAuth;

Route::prefix('api')->middleware('api')->group(function (): void {
    Connect::service(EchoHandler::class);
});

Route::prefix('secure')->group(function (): void {
    Connect::service(EchoHandler::class)->middleware(TestAuth::class);
});

Route::prefix('limited')->group(function (): void {
    Connect::service(EchoHandler::class)->middleware('throttle:2,1');
});
