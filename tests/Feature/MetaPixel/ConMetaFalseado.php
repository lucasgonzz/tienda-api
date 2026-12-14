<?php

namespace Tests\Feature\MetaPixel;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\HttpFactorySinSalida;

/**
 * Fixtures compartidas de los tests del píxel y la API de conversiones de Meta en la tienda
 * (misión meta-campanas-agente, ETAPA E2).
 *
 * ── Contrato que fijan estos helpers (E2.3 del PLAN) ───────────────────────────────────────────
 *
 *  - (Enmienda 17: el token y el código de prueba ya NO están en online_configurations sino en la tabla
 *    `meta_conversiones_credenciales`, por `online_configuration_id`; `configurar_meta()` acepta las claves
 *    `meta_capi_token` y `meta_capi_test_event_code` en `$cambios` y las escribe ahí.)
 *  - Las columnas `online_configurations.meta_pixel_id`, `meta_eventos_activos`, `meta_capi_token`
 *    (texto CIFRADO con `Crypt::encryptString`, igual que el cast `encrypted` de empresa-api) y
 *    `meta_capi_test_event_code`, y `orders.meta_purchase_enviado_at`, las crea empresa-api. Este
 *    repo no tiene migraciones: la base de testing las trae agregadas a mano
 *    (`.mision/columnas-contrato-e2.sql`). Por eso la configuración se escribe con `DB::table()`
 *    (no depende de `$fillable` ni de los casts del modelo de tienda, que es justo lo que se va a
 *    construir).
 *  - El evento sale a `https://graph.facebook.com/v24.0/<pixel>/events`. La versión se fija en
 *    `config('services.meta.graph_version')` (la clave que va a crear `config/services.php`); acá se
 *    la deja explícita en `v24.0` para que el test no dependa de otro valor por defecto.
 *  - El token viaja en el encabezado `Authorization: Bearer <token>` o en el cuerpo (`access_token`),
 *    NUNCA en la URL (Guzzle copia la URI entera en el mensaje de sus excepciones y el token
 *    terminaría en el log: misma regla que `MetaConversionesService` del admin).
 *
 * Nada sale a internet: `falsear_graph()` atiende `graph.facebook.com` y lo demás lo frena
 * `HttpFactorySinSalida` (el `TestCase` hace fallar al test que intente algo no falseado).
 */
trait ConMetaFalseado
{
    /** Id de píxel de prueba (15 dígitos: pasa la regla `^[0-9]{8,20}$` de la SPA). */
    protected static $PIXEL_DE_PRUEBA = '123456789012345';

    /** Token de la API de conversiones de prueba (FALSO). */
    protected static $TOKEN_DE_PRUEBA = 'EAAGtokenDePruebaE2-NoEsReal';

    /** Hash SHA-256 de `juan@mail.com` (valor fijado en E1-CA15). */
    protected static $HASH_EMAIL_JUAN = '9552778d32faab7c88be037a2c861852c40cd714e4f7de862ff62b7d921de287';

    /** Hash SHA-256 de `5493444123456` (teléfono de Juan con el 9, E1-CA15). */
    protected static $HASH_TELEFONO_JUAN = '919d2bdd5bb54e774b2b580cf0adb2b33a3adf949a8b73e61c2762b5e47445ea';

    /** Hash SHA-256 de la variante sin el 9, `543444123456` (E1-CA15). */
    protected static $HASH_TELEFONO_JUAN_SIN_9 = '328297046c2d3cde32c3b5b8d5fc6c99413b06499ea10e6d0fb8cfff0862ae30';

    /** @var array<int, string> Todo lo logueado desde `capturar_logs_de_meta()` (nivel, mensaje y contexto). */
    protected $logs_de_meta = [];

    /**
     * Deja la configuración de Meta del comercio en la base: píxel cargado, eventos prendidos y token
     * cifrado. Lo que se pase en `$cambios` pisa los valores por defecto (columna => valor).
     *
     * Exige que la base de testing tenga las columnas del contrato: si faltan, falla con un mensaje
     * claro en vez de dar un verde (o un rojo) por la razón equivocada.
     *
     * @param int $comercio_id `users.id` del dueño de la tienda.
     * @param array $cambios Columnas de `online_configurations` que pisan el default.
     * @return void
     */
    protected function configurar_meta($comercio_id, array $cambios = [])
    {
        // Enmienda 17: el token y el código de prueba viven en la tabla propia, no en online_configurations.
        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasTable('meta_conversiones_credenciales')
            && \Illuminate\Support\Facades\Schema::hasColumn('online_configurations', 'meta_pixel_id')
            && \Illuminate\Support\Facades\Schema::hasColumn('orders', 'meta_purchase_enviado_at'),
            'La base de testing no tiene el contrato E2 (ver .mision/columnas-contrato-e2.sql).'
        );

        // Existe la fila de configuración del comercio (la crea el ERP; acá la crea el test si falta).
        if (!DB::table('online_configurations')->where('user_id', $comercio_id)->exists()) {
            \App\OnlineConfiguration::create(['user_id' => $comercio_id]);
        }

        // Lo secreto va a la tabla nueva; lo público, a online_configurations.
        $secretos = [
            'capi_token'      => array_key_exists('meta_capi_token', $cambios) ? $cambios['meta_capi_token'] : Crypt::encryptString(self::$TOKEN_DE_PRUEBA),
            'test_event_code' => array_key_exists('meta_capi_test_event_code', $cambios) ? $cambios['meta_capi_test_event_code'] : null,
        ];

        unset($cambios['meta_capi_token'], $cambios['meta_capi_test_event_code']);

        DB::table('online_configurations')->where('user_id', $comercio_id)->update(array_merge([
            'meta_pixel_id'        => self::$PIXEL_DE_PRUEBA,
            'meta_eventos_activos' => 1,
        ], $cambios));

        $configuracion_id = DB::table('online_configurations')->where('user_id', $comercio_id)->value('id');

        DB::table('meta_conversiones_credenciales')->where('online_configuration_id', $configuracion_id)->delete();
        DB::table('meta_conversiones_credenciales')->insert(array_merge($secretos, [
            'online_configuration_id' => $configuracion_id,
            'user_id'                 => $comercio_id,
            'created_at'              => now(),
            'updated_at'              => now(),
        ]));
    }

    /**
     * Texto cifrado con una clave que NO es la APP_KEY de esta tienda: es lo que pasa en una tienda
     * vieja cuya APP_KEY no coincide con la de empresa. Descifrarlo tira `DecryptException`.
     *
     * @param string $texto_plano El token que "guardó empresa".
     * @return string El texto cifrado (formato `Crypt::encryptString`).
     */
    protected function cifrar_con_otra_clave($texto_plano)
    {
        $cifrador = new Encrypter(Encrypter::generateKey(config('app.cipher')), config('app.cipher'));

        $cifrado = $cifrador->encryptString($texto_plano);

        try {
            Crypt::decryptString($cifrado);
            $this->fail('Fixture: el texto cifrado con otra clave NO debería poder descifrarse con la APP_KEY de la tienda.');
        } catch (DecryptException $esperada) {
            // Es lo que tiene que pasar.
        }

        return $cifrado;
    }

    /**
     * Cambia el cliente HTTP por uno limpio que atiende `graph.facebook.com` con un 200 como el de
     * Meta (más los stubs extra que se pasen, que van primero: gana el primero que coincide).
     *
     * Se hace el `swap` a `HttpFactorySinSalida` (no a un `Factory` pelado) para conservar el freno de
     * internet del `TestCase`.
     *
     * @param array $otros Stubs adicionales (patrón de URL => respuesta o callable).
     * @return void
     */
    protected function falsear_graph(array $otros = [])
    {
        config(['services.meta.graph_version' => 'v24.0']);

        Http::swap(new HttpFactorySinSalida(app('events')));

        Http::fake(array_merge($otros, [
            'graph.facebook.com/*' => Http::response(['events_received' => 1, 'messages' => [], 'fbtrace_id' => 'TRACE-DE-PRUEBA'], 200),
        ]));
    }

    /**
     * Los pedidos que salieron hacia `graph.facebook.com`, en orden.
     *
     * @return array<int, \Illuminate\Http\Client\Request>
     */
    protected function pedidos_a_graph()
    {
        $salieron = [];

        foreach (Http::recorded() as $par) {
            $pedido = $par[0];

            if (strpos($pedido->url(), 'graph.facebook.com') !== false) {
                $salieron[] = $pedido;
            }
        }

        return $salieron;
    }

    /**
     * El cuerpo de un pedido a Meta como arreglo (JSON; si no es JSON, lo que el cliente HTTP haya
     * armado como datos).
     *
     * @param \Illuminate\Http\Client\Request $pedido
     * @return array
     */
    protected function cuerpo_del_pedido(Request $pedido)
    {
        $decodificado = json_decode($pedido->body(), true);

        return is_array($decodificado) ? $decodificado : (array) $pedido->data();
    }

    /**
     * El primer (y único) evento del cuerpo de un pedido a Meta (`data[0]`).
     *
     * @param \Illuminate\Http\Client\Request $pedido
     * @return array
     */
    protected function evento_del_pedido(Request $pedido)
    {
        $cuerpo = $this->cuerpo_del_pedido($pedido);

        $this->assertArrayHasKey('data', $cuerpo, 'El cuerpo a Meta tiene que traer `data` (lista de eventos).');
        $this->assertIsArray($cuerpo['data']);
        $this->assertCount(1, $cuerpo['data'], 'Cada pedido a Meta lleva exactamente un evento.');

        return $cuerpo['data'][0];
    }

    /**
     * Verifica que el token llegó a Meta por el encabezado `Authorization: Bearer` o por el cuerpo
     * (`access_token`) y que NO está en la URL.
     *
     * @param \Illuminate\Http\Client\Request $pedido
     * @param string $token El token en texto plano.
     * @return void
     */
    protected function afirmar_token_bien_enviado(Request $pedido, $token)
    {
        $autorizacion = (string) ($pedido->header('Authorization')[0] ?? '');
        $cuerpo       = $this->cuerpo_del_pedido($pedido);

        $por_encabezado = $autorizacion === 'Bearer '.$token;
        $por_cuerpo     = isset($cuerpo['access_token']) && $cuerpo['access_token'] === $token;

        $this->assertTrue($por_encabezado || $por_cuerpo, 'El token de la API de conversiones tiene que viajar en `Authorization: Bearer` o en el cuerpo `access_token`.');
        $this->assertStringNotContainsString($token, $pedido->url(), 'El token NO puede ir en la URL: una excepción de Guzzle la copiaría al log.');
    }

    /**
     * Empieza a juntar todo lo que se loguea (nivel, mensaje y contexto en JSON) en `$logs_de_meta`.
     * Se llama ANTES de disparar el pedido: los jobs `dispatchAfterResponse` loguean al terminar la
     * respuesta, dentro de la misma llamada de test.
     *
     * @return void
     */
    protected function capturar_logs_de_meta()
    {
        $this->logs_de_meta = [];

        app('events')->listen(MessageLogged::class, function (MessageLogged $evento) {
            $this->logs_de_meta[] = $evento->level.' '.$evento->message.' '.json_encode($evento->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
    }

    /**
     * Falla si alguna línea logueada contiene alguno de los textos prohibidos (el token en claro y su
     * versión cifrada: ni uno ni otro pueden terminar en un log).
     *
     * @param array<int, string> $prohibidos
     * @return void
     */
    protected function afirmar_logs_sin(array $prohibidos)
    {
        foreach ($this->logs_de_meta as $linea) {
            foreach ($prohibidos as $texto) {
                $this->assertStringNotContainsString($texto, $linea, 'El log no puede contener el token de la API de conversiones.');
            }
        }
    }

    /**
     * Falla si NO quedó ninguna línea de log (de cualquier nivel) que hable de Meta: el diseño dice que
     * un token que no se puede descifrar "se loguea sin el token", no que se calle.
     *
     * @return void
     */
    protected function afirmar_que_se_logueo_algo_de_meta()
    {
        $habla_de_meta = array_filter($this->logs_de_meta, function ($linea) {
            return (bool) preg_match('/\\bmeta\\b|\\bcapi\\b|conversions? api|conversiones|p[ií]xel|pixel/iu', $linea);
        });

        $this->assertNotEmpty($habla_de_meta, 'Un token que no se puede descifrar tiene que dejar un aviso en el log (sin el token).');
    }
}
