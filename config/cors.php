<?php

$origins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('WEB_ALLOWED_ORIGINS', 'http://localhost:8080,http://127.0.0.1:8080,http://127.0.0.1:8081'))
)));

return [

    'paths' => ['api/*', 'up'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $origins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition'],

    'max_age' => 600,

    'supports_credentials' => false,

];
