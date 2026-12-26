<?php

return [
    'tax_id' => env('ARCA_TAX_ID'),
    'certificate' => env('ARCA_CERTIFICATE_PEM'),
    'private_key' => env('ARCA_PRIVATE_KEY_PEM'),
    'environment' => env('ARCA_ENVIRONMENT', 'test'),
    'timeout' => (int) env('ARCA_TIMEOUT', 30),
    'cache_store' => env('ARCA_CACHE_STORE'),
    'wsaa_cache_ttl' => 60,
];
