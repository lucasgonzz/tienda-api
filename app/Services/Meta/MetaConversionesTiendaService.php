<?php

namespace App\Services\Meta;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Manda los eventos de la tienda a la API de conversiones de Meta (misión meta-campanas-agente, ETAPA E2).
 *
 * El píxel del navegador (`fbq`) y este servicio mandan el MISMO evento con el mismo `event_id` y Meta los
 * deduplica. Tres eventos nacen en el navegador (ViewContent, AddToCart, InitiateCheckout) y llegan por el relé
 * `POST /api/meta/eventos`; el Purchase lo manda SÓLO el servidor, con el pedido real.
 *
 * Configuración por comercio (la crea empresa-api; este repo no tiene migraciones): columnas
 * `online_configurations.meta_pixel_id` y `meta_eventos_activos` (públicas) y, en la tabla propia
 * `meta_conversiones_credenciales` (enmienda 17), `capi_token` (cifrado con la APP_KEY, que en una tienda es la de
 * empresa) y `test_event_code`, más `orders.meta_purchase_enviado_at` y
 * `orders.meta_datos_navegador`. Cada columna nueva se consulta con `Schema::hasColumn` cacheado: con la base
 * sin migrar (empresa sin actualizar) no se manda nada y nada se rompe.
 *
 * Reglas que NO se negocian:
 *  - El token viaja en `Authorization: Bearer`, NUNCA en la URL (Guzzle copia la URL entera en el mensaje de sus
 *    excepciones y el token terminaría en el log), y NUNCA se loguea (ni en claro ni cifrado).
 *  - Sin píxel, sin `meta_eventos_activos` o sin token: no se manda nada y no se marca nada.
 *  - Un token que no se puede descifrar (APP_KEY distinta en una tienda vieja): no se manda, se deja un aviso
 *    SIN el token y el pedido sigue su camino.
 *  - Los métodos que mandan nunca tiran: un problema con Meta no puede romper un pedido ni una respuesta.
 *  - El email, el teléfono y el external_id viajan en SHA-256 (ver {@see NormalizadorDeDatosMeta}); la IP y el
 *    user agent, sin hash (así lo pide Meta).
 */
class MetaConversionesTiendaService
{
    /** Eventos que el navegador puede mandar por el relé. Un Purchase falso inflaría la medición: no está. */
    const EVENTOS_DEL_NAVEGADOR = ['ViewContent', 'AddToCart', 'InitiateCheckout'];

    /** Moneda de los valores que se mandan a Meta. */
    const MONEDA = 'ARS';

    /** Forma válida de un id de píxel (la misma regla que aplica la SPA). */
    const REGEX_PIXEL = '/^[0-9]{8,20}$/';

    /** Tabla de empresa-api con el token y el código de prueba de la API de conversiones (enmienda 17). */
    const TABLA_DE_CREDENCIALES = 'meta_conversiones_credenciales';

    /**
     * Caché por proceso de `Schema::hasColumn` (clave `tabla.columna`): consultar el esquema en cada pedido
     * costaría una query de más a todos los compradores.
     *
     * @var array<string, bool>
     */
    private static $columnas = [];

    // ------------------------------------------------------------------------------------------
    // Esquema y configuración
    // ------------------------------------------------------------------------------------------

    /**
     * True si la columna existe en esta base (cacheado por proceso).
     *
     * @param string $tabla Nombre de la tabla.
     * @param string $columna Nombre de la columna.
     * @return bool
     */
    public static function columna_existe($tabla, $columna)
    {
        $clave = $tabla . '.' . $columna;

        if (!array_key_exists($clave, self::$columnas)) {
            try {
                self::$columnas[$clave] = Schema::hasColumn($tabla, $columna);
            } catch (\Throwable $e) {
                // Sin poder consultar el esquema se asume "no está" y no se cachea el error.
                return false;
            }
        }

        return self::$columnas[$clave];
    }

    /**
     * True si la tabla existe en esta base (cacheado por proceso, igual que {@see columna_existe()}).
     *
     * @param string $tabla Nombre de la tabla.
     * @return bool
     */
    public static function tabla_existe($tabla)
    {
        $clave = $tabla . '.*';

        if (!array_key_exists($clave, self::$columnas)) {
            try {
                self::$columnas[$clave] = Schema::hasTable($tabla);
            } catch (\Throwable $e) {
                return false;
            }
        }

        return self::$columnas[$clave];
    }

    /**
     * La configuración de Meta del comercio, o null si la base no tiene el esquema del contrato o el comercio no
     * tiene configuración.
     *
     * Enmienda 17: lo público (`meta_pixel_id`, `meta_eventos_activos`) vive en `online_configurations`, pero el
     * token y el código de prueba viven en la tabla propia `meta_conversiones_credenciales` (una fila por
     * `online_configuration_id`), para que una tienda vieja —que serializa `online_configuration` entera— jamás los
     * publique. Si falta la tabla o la fila, el token queda vacío y no se manda nada. Nunca se leen columnas de
     * secretos de `online_configurations`.
     *
     * Se lee con `DB::table` (no con el modelo): no depende de `$hidden` ni de los casts, y el token queda en su
     * texto cifrado de la base hasta que se lo descifra a propósito.
     *
     * @param int $commerce_id `users.id` del dueño de la tienda.
     * @return object|null Con `meta_pixel_id`, `meta_eventos_activos`, `meta_capi_token` y `meta_capi_test_event_code`
     *         (estos dos, de la tabla de credenciales; null si no hay fila).
     */
    private function fila_de_configuracion($commerce_id)
    {
        foreach (['meta_pixel_id', 'meta_eventos_activos'] as $columna) {
            if (!self::columna_existe('online_configurations', $columna)) {
                return null;
            }
        }

        $configuracion = DB::table('online_configurations')
            ->where('user_id', $commerce_id)
            ->select('id', 'meta_pixel_id', 'meta_eventos_activos')
            ->first();

        if (!$configuracion) {
            return null;
        }

        // Sin la tabla de credenciales (empresa sin actualizar) o sin su fila: no hay token.
        $configuracion->meta_capi_token           = null;
        $configuracion->meta_capi_test_event_code = null;

        if (self::tabla_existe(self::TABLA_DE_CREDENCIALES)) {
            $credenciales = DB::table(self::TABLA_DE_CREDENCIALES)
                ->where('online_configuration_id', $configuracion->id)
                ->orderBy('id', 'desc')
                ->first();

            if ($credenciales) {
                $configuracion->meta_capi_token           = $credenciales->capi_token;
                $configuracion->meta_capi_test_event_code = $credenciales->test_event_code;
            }
        }

        return $configuracion;
    }

    /**
     * True si el comercio tiene el envío a Meta configurado: eventos prendidos, píxel con forma válida y token
     * cargado. NO descifra el token (eso se hace recién al mandar): sirve para decidir, barato y al momento de
     * despachar, si vale la pena encolar un envío.
     *
     * @param int $commerce_id `users.id` del dueño de la tienda.
     * @return bool
     */
    public function hay_envio_configurado($commerce_id)
    {
        $fila = $this->fila_de_configuracion($commerce_id);

        if (!$fila || empty($fila->meta_eventos_activos)) {
            return false;
        }

        if (!preg_match(self::REGEX_PIXEL, (string) $fila->meta_pixel_id)) {
            return false;
        }

        return trim((string) $fila->meta_capi_token) !== '';
    }

    /**
     * Las credenciales listas para usar: píxel, token en claro y código de eventos de prueba.
     *
     * Si el token no se puede descifrar deja un aviso en el log SIN el token (ni en claro ni cifrado) y devuelve
     * null: no se manda nada.
     *
     * @param int $commerce_id `users.id` del dueño de la tienda.
     * @return array{pixel: string, token: string, test_event_code: string|null}|null Null si no hay envío posible.
     */
    private function credenciales($commerce_id)
    {
        if (!$this->hay_envio_configurado($commerce_id)) {
            return null;
        }

        $fila = $this->fila_de_configuracion($commerce_id);

        try {
            $token = Crypt::decryptString((string) $fila->meta_capi_token);
        } catch (\Throwable $e) {
            // Sólo la clase de la excepción: ni el texto cifrado ni nada derivado del token va al log.
            Log::warning('MetaConversionesTiendaService: no se pudo descifrar el token de la API de conversiones de Meta (la APP_KEY de la tienda no es la de empresa); no se manda el evento', [
                'commerce_id' => $commerce_id,
                'excepcion'   => get_class($e),
            ]);

            return null;
        }

        if (trim($token) === '') {
            return null;
        }

        $codigo = trim((string) $fila->meta_capi_test_event_code);

        return [
            'pixel'           => (string) $fila->meta_pixel_id,
            'token'           => $token,
            'test_event_code' => $codigo === '' ? null : $codigo,
        ];
    }

    // ------------------------------------------------------------------------------------------
    // Armado y envío
    // ------------------------------------------------------------------------------------------

    /**
     * Arma el `user_data` de un evento: los datos personales en SHA-256, la IP y el user agent sin hash.
     * Las claves vacías no se mandan.
     *
     * @param array $crudo Claves opcionales: `ip`, `user_agent`, `fbp`, `fbc`, `email`, `phone`, `external_id`.
     * @return array El `user_data` de Meta.
     */
    public function armar_user_data(array $crudo)
    {
        $user_data = [];

        // Lo que identifica al navegador va tal cual (Meta lo pide sin hash).
        foreach (['ip' => 'client_ip_address', 'user_agent' => 'client_user_agent', 'fbp' => 'fbp', 'fbc' => 'fbc'] as $origen => $destino) {
            if (isset($crudo[$origen]) && is_string($crudo[$origen]) && $crudo[$origen] !== '') {
                $user_data[$destino] = $crudo[$origen];
            }
        }

        // Los datos personales, siempre hasheados.
        $email = NormalizadorDeDatosMeta::hash_email(isset($crudo['email']) ? $crudo['email'] : null);

        if ($email !== null) {
            $user_data['em'] = [$email];
        }

        $telefonos = array_values(array_unique(array_filter([
            NormalizadorDeDatosMeta::hash_telefono(isset($crudo['phone']) ? $crudo['phone'] : null),
            NormalizadorDeDatosMeta::hash_telefono_sin_9(isset($crudo['phone']) ? $crudo['phone'] : null),
        ])));

        if (!empty($telefonos)) {
            $user_data['ph'] = $telefonos;
        }

        $external_id = NormalizadorDeDatosMeta::hash_external_id(isset($crudo['external_id']) ? $crudo['external_id'] : null);

        if ($external_id !== null) {
            $user_data['external_id'] = [$external_id];
        }

        return $user_data;
    }

    /**
     * Manda un evento a la API de conversiones del píxel del comercio. Nunca tira.
     *
     * @param int $commerce_id `users.id` del dueño de la tienda.
     * @param string $nombre `ViewContent`, `AddToCart`, `InitiateCheckout` o `Purchase`.
     * @param string $event_id Id del evento (el mismo que el `eventID` del fbq cuando lo hay).
     * @param array $user_data Ver {@see armar_user_data()}.
     * @param array $custom_data `custom_data` del evento (value, currency, content_ids...).
     * @param string|null $event_source_url URL de la página donde ocurrió.
     * @return bool True si Meta aceptó el evento. False si no estaba configurado, no se pudo descifrar el token o falló.
     */
    public function enviar_evento($commerce_id, $nombre, $event_id, array $user_data, array $custom_data = [], $event_source_url = null)
    {
        $credenciales = $this->credenciales($commerce_id);

        if ($credenciales === null) {
            return false;
        }

        // El evento: `action_source=website` exige client_user_agent (lo pone el que llama cuando lo tiene).
        $evento = [
            'event_name'    => $nombre,
            'event_time'    => time(),
            'event_id'      => $event_id,
            'action_source' => 'website',
            'user_data'     => (object) $user_data,
        ];

        if (!empty($event_source_url)) {
            $evento['event_source_url'] = $event_source_url;
        }

        if (!empty($custom_data)) {
            $evento['custom_data'] = $custom_data;
        }

        $cuerpo = ['data' => [$evento]];

        // El código de eventos de prueba va al nivel de `data`, no dentro del evento.
        if ($credenciales['test_event_code'] !== null) {
            $cuerpo['test_event_code'] = $credenciales['test_event_code'];
        }

        $url = 'https://graph.facebook.com/' . config('services.meta.graph_version', 'v24.0') . '/' . $credenciales['pixel'] . '/events';

        try {
            // El token va en el encabezado Authorization: Bearer, jamás en la URL.
            $respuesta = Http::withToken($credenciales['token'])
                ->acceptJson()
                ->timeout((int) config('services.meta.timeout', 5))
                ->post($url, $cuerpo);

            if (!$respuesta->successful()) {
                // Sólo el estado y el código de error de Meta: el cuerpo del pedido (datos hasheados) y el token no se loguean.
                Log::warning('MetaConversionesTiendaService: Meta rechazó el evento de la API de conversiones', [
                    'commerce_id' => $commerce_id,
                    'evento'      => $nombre,
                    'status'      => $respuesta->status(),
                    'codigo'      => $respuesta->json('error.code'),
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('MetaConversionesTiendaService: no se pudo mandar el evento a Meta', [
                'commerce_id' => $commerce_id,
                'evento'      => $nombre,
                'excepcion'   => get_class($e),
            ]);

            return false;
        }
    }

    /**
     * Manda un evento que nació en el navegador (ViewContent, AddToCart, InitiateCheckout) con el `event_id`
     * del fbq. Nunca tira.
     *
     * @param int $commerce_id `users.id` del dueño de la tienda.
     * @param array $datos `event_name`, `event_id`, `event_source_url`, `fbp`, `fbc`, `ip`, `user_agent`, `custom_data`.
     * @return bool Ver {@see enviar_evento()}.
     */
    public function enviar_evento_del_navegador($commerce_id, array $datos)
    {
        // Doble llave: aunque el controlador ya filtró, un Purchase nunca sale por este camino.
        if (!isset($datos['event_name']) || !in_array($datos['event_name'], self::EVENTOS_DEL_NAVEGADOR, true)) {
            return false;
        }

        return $this->enviar_evento(
            $commerce_id,
            $datos['event_name'],
            (string) $datos['event_id'],
            $this->armar_user_data($datos),
            isset($datos['custom_data']) && is_array($datos['custom_data']) ? $datos['custom_data'] : [],
            isset($datos['event_source_url']) ? $datos['event_source_url'] : null
        );
    }

    /**
     * Manda el Purchase de un pedido, una sola vez por pedido. Nunca tira.
     *
     * El candado es `UPDATE orders SET meta_purchase_enviado_at = now() WHERE id = ? AND meta_purchase_enviado_at IS NULL`:
     * aunque el webhook de Mercado Pago llegue tres veces (o el job corra de nuevo), sólo el que gana la
     * actualización manda. Si el envío está apagado o falta el token NO se marca (el candado no se gasta: si el
     * dueño lo prende después, un pago posterior todavía puede mandarlo). Si Meta no acepta el evento se
     * libera la marca para que un reintento pueda volver a probar (Meta deduplica por `event_id` determinista).
     *
     * El `event_id` es `cc-pedido-<id>`: el mismo que usa el píxel del navegador en la página de gracias.
     * `value` es `orders.total`. Los datos del navegador (IP, user agent, fbp, fbc, URL) salen de
     * `orders.meta_datos_navegador`, que se escribe al crear el pedido (ver {@see guardar_datos_del_navegador()}).
     *
     * @param int $order_id Id del pedido.
     * @return bool True si se mandó el Purchase.
     */
    public function enviar_purchase_del_pedido($order_id)
    {
        if (!self::columna_existe('orders', 'meta_purchase_enviado_at')) {
            return false;
        }

        $pedido = DB::table('orders')->where('id', $order_id)->first();

        if (!$pedido) {
            return false;
        }

        // Sin configuración o sin token descifrable no se marca nada.
        if ($this->credenciales($pedido->user_id) === null) {
            return false;
        }

        // El candado: gana una sola ejecución.
        $ganadas = DB::table('orders')
            ->where('id', $order_id)
            ->whereNull('meta_purchase_enviado_at')
            ->update(['meta_purchase_enviado_at' => now()]);

        if ($ganadas !== 1) {
            return false;
        }

        // Los datos del navegador que se guardaron al crear el pedido (la columna puede no existir).
        $navegador = [];

        if (self::columna_existe('orders', 'meta_datos_navegador')) {
            $decodificado = json_decode((string) ($pedido->meta_datos_navegador ?? ''), true);
            $navegador    = is_array($decodificado) ? $decodificado : [];
        }

        $comprador = $pedido->buyer_id ? DB::table('buyers')->where('id', $pedido->buyer_id)->first() : null;

        $user_data = $this->armar_user_data([
            'ip'          => isset($navegador['client_ip_address']) ? $navegador['client_ip_address'] : null,
            'user_agent'  => isset($navegador['client_user_agent']) ? $navegador['client_user_agent'] : null,
            'fbp'         => isset($navegador['fbp']) ? $navegador['fbp'] : null,
            'fbc'         => isset($navegador['fbc']) ? $navegador['fbc'] : null,
            'email'       => $comprador ? ($comprador->email ?? null) : null,
            'phone'       => $comprador ? ($comprador->phone ?? null) : null,
            'external_id' => $comprador ? $comprador->id : null,
        ]);

        $enviado = $this->enviar_evento(
            $pedido->user_id,
            'Purchase',
            'cc-pedido-' . $pedido->id,
            $user_data,
            ['value' => (float) $pedido->total, 'currency' => self::MONEDA],
            isset($navegador['event_source_url']) ? $navegador['event_source_url'] : null
        );

        if (!$enviado) {
            // Meta no lo aceptó: se libera el candado para que un reintento (otro webhook) pueda probar de nuevo.
            DB::table('orders')->where('id', $order_id)->update(['meta_purchase_enviado_at' => null]);
        }

        return $enviado;
    }

    // ------------------------------------------------------------------------------------------
    // Enganche con el pedido y el webhook
    // ------------------------------------------------------------------------------------------

    /**
     * Guarda en el pedido los datos del navegador del comprador (IP y user agent del POST, más el campo opcional
     * `meta` del cuerpo: fbp, fbc, event_source_url), para que el Purchase del webhook de Mercado Pago —que llega
     * desde los servidores de MP y no desde el navegador— pueda salir con `client_user_agent`, que Meta exige con
     * `action_source=website`. Sin la columna (empresa sin actualizar) no hace nada. Nunca tira.
     *
     * @param int $order_id Id del pedido recién creado.
     * @param \Illuminate\Http\Request $request El POST del pedido.
     * @return void
     */
    public static function guardar_datos_del_navegador($order_id, Request $request)
    {
        try {
            if (!self::columna_existe('orders', 'meta_datos_navegador')) {
                return;
            }

            // Campo opcional de la SPA nueva: una SPA vieja no lo manda y el pedido sale igual.
            $meta = $request->input('meta');
            $meta = is_array($meta) ? $meta : [];

            $datos = [
                'client_ip_address' => $request->ip(),
                'client_user_agent' => self::texto_acotado($request->userAgent(), 500),
                'fbp'               => self::texto_acotado(isset($meta['fbp']) ? $meta['fbp'] : null, 100),
                'fbc'               => self::texto_acotado(isset($meta['fbc']) ? $meta['fbc'] : null, 200),
                'event_source_url'  => self::texto_acotado(isset($meta['event_source_url']) ? $meta['event_source_url'] : null, 500),
            ];

            DB::table('orders')->where('id', $order_id)->update([
                'meta_datos_navegador' => json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        } catch (\Throwable $e) {
            // Dato auxiliar: un problema acá no puede tocar el pedido.
            Log::warning('MetaConversionesTiendaService: no se pudieron guardar los datos del navegador del pedido', [
                'order_id'  => $order_id,
                'excepcion' => get_class($e),
            ]);
        }
    }

    /**
     * Encola el Purchase del pedido para DESPUÉS de la respuesta y del commit (mismo patrón que los mails y el
     * aviso al asistente: el pedido tiene que estar commiteado para que el job lo lea, y un Meta lento no demora
     * al comprador). Sólo encola si el comercio tiene el envío configurado: así un pedido de un comercio sin
     * píxel no deja un job colgado que corra más tarde con otra configuración. Nunca tira.
     *
     * @param int $order_id Id del pedido.
     * @param int $commerce_id `users.id` del dueño de la tienda.
     * @return void
     */
    public static function programar_purchase_al_commit($order_id, $commerce_id)
    {
        try {
            if (!self::columna_existe('orders', 'meta_purchase_enviado_at') || !(new self())->hay_envio_configurado($commerce_id)) {
                return;
            }

            $encolar = static function () use ($order_id, $commerce_id) {
                try {
                    \App\Jobs\EnviarEventoMetaJob::dispatchAfterResponse($commerce_id, \App\Jobs\EnviarEventoMetaJob::TIPO_PURCHASE, ['order_id' => $order_id]);
                } catch (\Throwable $ignorado) {
                    // El pedido ya confirmado no depende de Meta.
                }
            };

            if (DB::transactionLevel() > 0) {
                DB::afterCommit($encolar);
            } else {
                $encolar();
            }
        } catch (\Throwable $ignorado) {
            // Error auxiliar: no modificar el resultado del pedido persistido.
        }
    }

    /**
     * Recorta un texto al largo máximo; devuelve null si no es un texto o queda vacío.
     *
     * @param mixed $valor El valor crudo.
     * @param int $largo_maximo Largo máximo en caracteres.
     * @return string|null
     */
    public static function texto_acotado($valor, $largo_maximo)
    {
        if (!is_string($valor)) {
            return null;
        }

        $valor = trim($valor);

        return $valor === '' ? null : mb_substr($valor, 0, $largo_maximo);
    }
}
