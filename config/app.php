<?php

return [
    'name' => env('APP_NAME', 'PankhCMS'),
    // Single source of truth for the application version (API status
    // endpoint, release tooling).
    'version' => '1.0.0',
    'env' => env('APP_ENV', 'production'),
    // APP_DEBUG=true exposes exception details on the 500 page. Only
    // enable this on trusted development machines.
    'debug' => env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://localhost'),
];
