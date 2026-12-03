<?php

// The front controller of the test app, for PHP's built-in server:
//   php -S 127.0.0.1:8080 tests/Server/index.php

declare(strict_types=1);

use Illuminate\Http\Request;

/** @var Illuminate\Foundation\Application $app */
$app = require __DIR__.'/app.php';

$app->handleRequest(Request::capture());
