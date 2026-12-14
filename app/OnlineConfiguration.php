<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class OnlineConfiguration extends Model
{
    protected $guarded = [];

    /**
     * 🔴 CRITICO: CommerceController@commerce es un endpoint PUBLICO (sin auth) que devuelve este
     * modelo entero a cualquier visitante de la tienda. Sin este $hidden, la configuracion SMTP del
     * comercio (host, usuario, y el blob encriptado de la contraseña) viaja en esa respuesta.
     * $hidden solo afecta la serializacion a JSON: el acceso desde PHP (ClientMailConfigHelper) sigue
     * funcionando normal.
     */
    protected $hidden = [
        'mail_enabled',
        'mail_host',
        'mail_port',
        'mail_encryption',
        'mail_username',
        'mail_password',
        'mail_from_address',
        'mail_from_name',
        'mail_notificacion_pedidos',
        // Mismo motivo que las columnas de mail de arriba (prompt 590, grupo 164): este modelo
        // viaja entero en la respuesta PUBLICA de CommerceController@commerce. 🔴 El login con
        // Google se saco el 14/10/2026, pero las columnas siguen en la base (las escribe el ERP) y
        // por eso siguen ocultas: sacar el login no vuelve publicas las credenciales.
        'google_client_id',
        'google_client_secret',
        /*
         * Credenciales de Mercado Pago y Zippin (mision de seguridad, 15/8/2026). Cada comercio
         * conecta su propia cuenta por OAuth desde el ERP; empresa-api las guarda cifradas (cast
         * 'encrypted' en su app/Models/OnlineConfiguration.php) y las oculta. Este repo no tenia
         * ni el cast ni el $hidden, asi que serializaba el ciphertext crudo en la respuesta
         * PUBLICA de CommerceController@commerce. Medido con centinelas: los cinco salian.
         *
         * Que viajen cifrados no los vuelve inofensivos: es material secreto publicado en una
         * URL sin autenticacion.
         *
         * Verificado antes de ocultarlas: ni tienda-api ni tienda-spa leen ninguna de estas
         * columnas (cero coincidencias en los dos repos). La public_key de Mercado Pago que usa
         * el SPA para el brick de pago sale de payment_methods.public_key
         * (components/payment/components/payment-method/CardPaymentMethod.vue:66), no de aca.
         */
        'mp_access_token',
        'mp_refresh_token',
        'mp_user_id',
        'mp_public_key',
        'zippin_access_token',
        'zippin_refresh_token',
        'zippin_account_id',
        'reserva_stock_tienda_url',
        'reserva_stock_tienda_protocolo',
        'reserva_stock_erp_protocolo',
        // API de conversiones de Meta (mision meta-campanas-agente, E2). El token (cifrado en la base por
        // empresa-api) permite mandarle eventos falsos al pixel del comercio, y el codigo de eventos de prueba
        // es de uso interno: ninguno de los dos puede salir en la respuesta PUBLICA de CommerceController@commerce.
        // El pixel (meta_pixel_id) y el interruptor (meta_eventos_activos) SI viajan: tienda-spa los necesita.
        // MetaConversionesTiendaService los lee de la base directo, no por este modelo.
        'meta_capi_token',
        'meta_capi_test_event_code',
    ];

    protected $casts = [
        'mail_enabled' => 'boolean',
        'mail_port' => 'integer',
        // Mismo cast que en empresa-api: la contraseña se guarda encriptada con la APP_KEY y se
        // desencripta al leer el atributo.
        'mail_password' => 'encrypted',
        'notificar_pedido_al_negocio' => 'boolean',
        'notificar_pedido_al_cliente' => 'boolean',
        'avisar_ingreso_stock_por_mail' => 'boolean',
        // Login con Google de la tienda online (prompt 590, grupo 164).
        'google_login_enabled' => 'boolean',
        // Si se muestra el stock disponible en la ficha del articulo. La columna la agrega
        // empresa-api (tienda-api no corre migrate sobre online_configurations, solo la lee).
        'mostrar_stock_disponible' => 'boolean',
        // Si la tienda ignora el stock de los articulos (los trata como si tuvieran stock
        // null: siempre disponibles, sin tope). Mismo criterio que mostrar_stock_disponible:
        // la columna la agrega empresa-api, este repo solo la lee.
        'ignorar_stock' => 'boolean',
        'permitir_pedidos_sin_stock' => 'boolean',
        // Avisar en el carrito que el producto esta en carritos de otros y puede agotarse (mision
        // carritos-ajuste-stock). La columna la agrega empresa-api: este repo solo la lee.
        'avisar_puede_agotarse' => 'boolean',
        'reservar_stock_pedidos_web' => 'boolean',
        // Si la tienda muestra la seccion "Novedades" del home y el item "Marca" de la barra de
        // navegacion. Prendidos de fabrica (default 1). Las columnas las agrega empresa-api en su
        // migracion de online_configurations: este repo solo las lee. Cast boolean para que
        // tienda-spa reciba un tipo consistente en CommerceController@commerce.
        'mostrar_novedades_en_home' => 'boolean',
        'mostrar_marca_en_nav' => 'boolean',
        // Interruptor "mandar eventos a Meta" (E2): la columna la agrega empresa-api; cast boolean para que
        // tienda-spa reciba true/false y no 0/1.
        'meta_eventos_activos' => 'boolean',
    ];

    function online_price_type() {
        return $this->belongsTo(OnlinePriceType::class);
    }

    function online_template() {
        return $this->belongsTo(OnlineTemplate::class);
    }
}
