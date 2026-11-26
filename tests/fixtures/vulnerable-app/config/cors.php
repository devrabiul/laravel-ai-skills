<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => ['*'],
    'allowed_origins_patterns' => ['#example\.com#'],
    'allowed_headers' => ['*'],
    'supports_credentials' => true,
];
