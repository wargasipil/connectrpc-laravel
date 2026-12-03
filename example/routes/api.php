<?php

// In an app this is routes/api.php. Laravel's "api" prefix and middleware
// group apply, so the methods are at
//   POST /api/greet.v1.GreetService/Greet       (and GET: NO_SIDE_EFFECTS)
//   POST /api/greet.v1.GreetService/GreetMany

use Example\GreetHandler;
use Wargasipil\ConnectRpc\Laravel\Facades\Connect;

Connect::service(GreetHandler::class);

// With route middleware, as for any route:
//   Connect::service(GreetHandler::class)->middleware(['auth:sanctum', 'throttle:60,1']);
