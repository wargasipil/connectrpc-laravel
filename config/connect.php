<?php

// Settings of wargasipil/connectrpc-laravel. Publish this file with
// `php artisan vendor:publish --tag=connect-config` to change them.

return [
    /*
     | Largest request message, in bytes: the body of a unary call, or one
     | message of a stream. It is checked as the message arrives and again
     | after gzip decompression. Bigger requests fail with
     | resource_exhausted. PHP's post_max_size still applies before this.
     */
    'max_message_size' => env('CONNECT_MAX_MESSAGE_SIZE', 4 * 1024 * 1024),

    /*
     | Hard cap on the bytes gzip decompression may produce, whatever
     | max_message_size says. Protects against small compressed requests
     | that expand to huge ones ("gzip bombs"), also when max_message_size
     | is 0 (no limit).
     */
    'max_decompressed_size' => env('CONNECT_MAX_DECOMPRESSED_SIZE', 4 * 1024 * 1024),

    /*
     | Whether clients see the real message of unexpected exceptions. When
     | false they get "internal error". null follows APP_DEBUG.
     */
    'debug' => env('CONNECT_DEBUG'),
];
