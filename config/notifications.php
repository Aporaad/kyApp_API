<?php

return [
    // السرّان يُحقنان من .env محلي غير متتبع؛ لا تُضع قيماً افتراضية قابلة للاستخدام.
    'ingest_token' => env('NOTIF_INGEST_TOKEN', ''),
    'firebase_credentials' => env('FIREBASE_CREDENTIALS', ''),
    'http_timeout' => (int) env('NOTIF_HTTP_TIMEOUT', 10),
];
