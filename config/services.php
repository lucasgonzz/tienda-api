<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // Desactivado sin claves por defecto. Activado incompleto bloquea pedidos invitados.
    'turnstile' => [
        'enabled' => env('TURNSTILE_ENABLED',
            env('TURNSTILE_SITE_KEY', '') !== '' || env('TURNSTILE_SECRET_KEY', '') !== '' ? null : false),
        'site_key' => env('TURNSTILE_SITE_KEY', ''),
        'secret_key' => env('TURNSTILE_SECRET_KEY', ''),
        'hostname' => env('TURNSTILE_HOSTNAME', ''),
        'action' => env('TURNSTILE_ACTION', 'checkout'),
    ],

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Repositorio público: prohibido volver a escribir client_id/client_secret/redirect reales en
    // el código. Se cargan únicamente desde el .env (default vacío si no está configurado).
    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID', ''),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET', ''),
        'redirect' => env('FACEBOOK_REDIRECT_URI', '')
        // 'redirect' => 'http://localhost:8080/auth/facebook/callback'
    ],

    // API de Zipnova (envíos por correo), misión zipnova-envios 14/9/2026. Acá NO hay credenciales:
    // cada comercio conecta su cuenta desde el ERP y el token viaja cifrado en platform_connectors.
    // Solo el host (configurable sin tocar código) y las opciones SSL: el PHP de wamp no valida el
    // certificado si no se le pasa el bundle, y desactivar la verificación no es opción porque en
    // ese header viaja el token. Mismo bloque que empresa-api (App\Services\Zipnova\ZipnovaClient).
    'zipnova' => [
        'base_url'         => env('ZIPNOVA_BASE_URL', 'https://api.zipnova.com.ar/v2'),
        // Más corto que en el ERP (20 s): acá cotiza un endpoint público y un worker PHP
        // colgado esperando a Zipnova es un worker menos para todos los compradores.
        'timeout'          => (int) env('ZIPNOVA_TIMEOUT', 10),
        // Sin reintento ante 429: el límite de Zipnova es por IP del servidor (compartida por
        // todas las tiendas del shared) y dormir 5 s por comprador frenaría al cliente entero.
        'reintento_429'    => (bool) env('ZIPNOVA_REINTENTO_429', false),
        'guzzle_verify'    => env('ZIPNOVA_GUZZLE_VERIFY_SSL', true),
        'guzzle_ca_bundle' => env('ZIPNOVA_GUZZLE_CA_BUNDLE', ''),
    ],

    // Andreani directo, misión envios-andreani (25/11/2026): segunda opción de envío por correo, al lado de
    // Zipnova. Sin credenciales a nivel instancia (cada comercio carga su número de cliente y contratos en el ERP).
    // Mismo bloque que empresa-api (App\Services\Andreani\AndreaniClient), con el timeout más corto (5 s): acá cotiza un
    // endpoint público y Andreani tarda o cae sin que eso pueda frenar la cotización de Zipnova.
    'andreani' => [
        'base_url'         => env('ANDREANI_BASE_URL', 'https://apis.andreani.com'),
        // 5 s: con Andreani lento la ficha del producto espera como mucho una tarifa (ver AndreaniCotizadorService).
        'timeout'          => (int) env('ANDREANI_TIMEOUT', 5),
        'guzzle_verify'    => filter_var(env('ANDREANI_GUZZLE_VERIFY_SSL', true), FILTER_VALIDATE_BOOLEAN),
        'guzzle_ca_bundle' => env('ANDREANI_GUZZLE_CA_BUNDLE', ''),
    ],

    // API de conversiones de Meta (misión meta-campanas-agente, ETAPA E2). Acá NO hay credenciales: cada comercio
    // carga su píxel y su token en la configuración de la tienda (empresa) y viajan por la base compartida.
    // Mismo bloque de versión que el admin y empresa-api.
    'meta' => [
        'graph_version' => env('META_GRAPH_VERSION', 'v24.0'),
        // Segundos que se espera a Meta: el envío corre después de la respuesta, pero un worker colgado es un worker menos.
        'timeout'       => (int) env('META_TIMEOUT', 5),
    ],

];
