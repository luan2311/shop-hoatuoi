<?php

return [
    'compose_project' => env('NOSQL_COMPOSE_PROJECT', 'flower-nosql'),
    'enabled' => env('NOSQL_ENABLED', false),
    'strict_srs' => env('NOSQL_STRICT_SRS', false),
    'audit_retention' => (int) env('NOSQL_AUDIT_RETENTION_SECONDS', 15552000),
    'bridge_url' => env('NOSQL_BRIDGE_URL', 'http://127.0.0.1:8789'),
    'bridge_token' => env('NOSQL_BRIDGE_TOKEN'),
    'product_ttl' => (int) env('NOSQL_PRODUCT_TTL', 300),
    'cart_ttl' => 604800,
    'ranking_days' => 90,
];
