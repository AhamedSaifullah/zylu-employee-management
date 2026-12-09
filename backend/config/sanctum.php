<?php

return [
    'stateful' => [],
    'guard' => [],
    'routes' => false,
    'expiration' => 1440,
    'last_used_at' => false,
    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),
];
