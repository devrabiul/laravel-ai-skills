<?php

return [
    'driver' => env('SESSION_DRIVER', 'database'),
    'secure' => env('SESSION_SECURE_COOKIE'),
    'http_only' => false,
    'same_site' => 'lax',
];
