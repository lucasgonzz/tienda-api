<?php

return [
    // Dejar el proveedor vacío mantiene disponible sólo la selección manual.
    'plate_provider' => env('PLATE_LOOKUP_PROVIDER', ''),
    'clasificar_api_key' => env('CLASIFICAR_API_KEY'),
    // El resultado técnico se guarda durante un período acotado. Cero desactiva la caché.
    'plate_cache_seconds' => (int) env('PLATE_LOOKUP_CACHE_SECONDS', 900),
    'plate_requests_per_minute' => (int) env('PLATE_LOOKUP_REQUESTS_PER_MINUTE', 5),
];
