<?php

namespace Tests\Feature\MetaPixel;

use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * `POST /api/meta/eventos`: el relé de los eventos del navegador hacia la API de conversiones de
 * Meta (misión meta-campanas-agente, ETAPA E2: criterios E2-CA4 y E2-CA6).
 *
 * ── Qué fija ──────────────────────────────────────────────────────────────────────────────────
 *
 * El píxel del navegador (`fbq`) y el servidor mandan el MISMO evento con el mismo `event_id`, y Meta
 * los deduplica (ventana de 48 h, mismo nombre de evento). Esta clase fija el lado servidor de los
 * tres eventos que nacen en el navegador (`ViewContent`, `AddToCart`, `InitiateCheckout`):
 *
 *  - CA4: un `AddToCart` con `event_id=atc-…` sale a `graph.facebook.com/v24.0/<pixel>/events` con ese
 *    mismo `event_id`, `action_source=website`, la IP y el user agent del pedido y `custom_data.value`;
 *    un `Purchase` desde el navegador se rechaza con 422 y no sale nada (un Purchase falso inflaría la
 *    medición: el Purchase lo manda sólo el servidor, con el pedido real); con `meta_eventos_activos=0`
 *    o sin token responde 202 y no sale nada.
 *  - CA6: un token que no se puede descifrar (tienda vieja con otra APP_KEY) no manda nada, no rompe y
 *    el log no contiene el token (ni en claro ni cifrado).
 *
 * ── Configuración que fijan estos tests ───────────────────────────────────────────────────────
 *
 *  - `config('services.meta.graph_version')` = `v24.0` (clave nueva de `config/services.php`).
 *  - Ruta pública `POST /api/meta/eventos`, cuerpo `{commerce_id, event_name, event_id,
 *    event_source_url, fbp?, fbc?, custom_data?: {content_ids?, value?, currency?}}`, respuesta 202
 *    `{ok:true}` o 422 `{error}` (E2.3 del PLAN).
 *  - Con `meta_capi_test_event_code` cargado el cuerpo a Meta lleva `test_event_code` al nivel de
 *    `data` (no dentro del evento), como pide la API.
 *  - El token puede ir en `Authorization: Bearer` o en el cuerpo, jamás en la URL.
 *  - La SPA manda el evento con `sendBeacon` y un Blob `text/plain;charset=UTF-8` (sin preflight de CORS y sin
 *    `X-XSRF-TOKEN`): el relé tiene que leer el JSON crudo y `api/meta/eventos` tiene que estar en
 *    `VerifyCsrfToken::$except` (archivo que el bloque E2.4 del PLAN no lista: ver el informe).
 *
 * ── Por qué fallan hoy ────────────────────────────────────────────────────────────────────────
 *
 * La ruta no existe todavía (404). Ningún test sale a internet: Meta se falsea con `Http::fake()` y lo
 * demás lo frena `HttpFactorySinSalida`.
 */
class EventosDelNavegadorTest extends TestCase
{
    use DatabaseTransactions;
    use ConMetaFalseado;

    const RUTA = '/api/meta/eventos';

    /** IP y user agent con los que "llega" el pedido del navegador: son los que tienen que salir hacia Meta. */
    const IP_DEL_NAVEGADOR = '203.0.113.9';
    const USER_AGENT_DEL_NAVEGADOR = 'Mozilla/5.0 (X11; Linux x86_64) TestMeta/1.0';

    /** @var \App\User El comercio dueño de la tienda. */
    private $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->comercio = User::create([
            'name'     => 'Comercio Pixel Test',
            'email'    => 'pixel-'.Str::random(10).'@test.local',
            'password' => bcrypt('secreto'),
            'status'   => 'commerce',
        ]);

        $this->configurar_meta($this->comercio->id);
    }

    /**
     * El cuerpo que manda la SPA al relé (contrato E2.3).
     *
     * @param array $pisar Campos que pisan el default (en profundidad).
     * @return array
     */
    private function cuerpo_de_la_spa(array $pisar = [])
    {
        return array_replace_recursive([
            'commerce_id'      => $this->comercio->id,
            'event_name'       => 'AddToCart',
            'event_id'         => 'atc-0b6f1c2e-5d7a-4e0a-9d3b-2f4f8a1c7e11',
            'event_source_url' => 'https://tienda.test/articulo/zapatilla-roja',
            'fbp'              => 'fb.1.1765700000000.1234567890',
            'fbc'              => 'fb.1.1765700000000.AbCdEfGhIjKlMnOp',
            'custom_data'      => [
                'content_ids' => [4321],
                'value'       => 1500.5,
                'currency'    => 'ARS',
            ],
        ], $pisar);
    }

    /**
     * Manda el evento como lo haría el navegador: con su IP y su user agent.
     *
     * @param array $cuerpo
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar_desde_el_navegador(array $cuerpo)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::IP_DEL_NAVEGADOR])
            ->withHeaders(['User-Agent' => self::USER_AGENT_DEL_NAVEGADOR])
            ->postJson(self::RUTA, $cuerpo);
    }

    /**
     * CA4: un AddToCart sale a Meta con el mismo event_id, action_source website, la IP y el user
     * agent del pedido y el valor del carrito.
     */
    public function test_un_add_to_cart_sale_a_meta_con_el_mismo_event_id_la_ip_y_el_user_agent()
    {
        $this->falsear_graph();

        $this->enviar_desde_el_navegador($this->cuerpo_de_la_spa())
            ->assertStatus(202)
            ->assertJson(['ok' => true]);

        $pedidos = $this->pedidos_a_graph();

        $this->assertCount(1, $pedidos, 'Un evento del navegador = un pedido a Meta.');
        $this->assertSame(
            'https://graph.facebook.com/v24.0/'.self::$PIXEL_DE_PRUEBA.'/events',
            strtok($pedidos[0]->url(), '?'),
            'El evento va al endpoint /events del píxel del comercio, versión v24.0.'
        );
        $this->assertSame('POST', $pedidos[0]->method());

        $evento = $this->evento_del_pedido($pedidos[0]);

        $this->assertSame('AddToCart', $evento['event_name']);
        $this->assertSame('atc-0b6f1c2e-5d7a-4e0a-9d3b-2f4f8a1c7e11', $evento['event_id'], 'El MISMO event_id que el fbq del navegador: es lo que permite deduplicar.');
        $this->assertSame('website', $evento['action_source']);
        $this->assertSame('https://tienda.test/articulo/zapatilla-roja', $evento['event_source_url']);
        $this->assertIsInt($evento['event_time']);
        $this->assertEqualsWithDelta(time(), $evento['event_time'], 300, 'event_time en segundos Unix, de ahora.');

        $this->assertSame(self::IP_DEL_NAVEGADOR, $evento['user_data']['client_ip_address'], 'La IP del navegador, SIN hash (así lo pide Meta).');
        $this->assertSame(self::USER_AGENT_DEL_NAVEGADOR, $evento['user_data']['client_user_agent'], 'El user agent del navegador, SIN hash.');
        $this->assertSame('fb.1.1765700000000.1234567890', $evento['user_data']['fbp']);
        $this->assertSame('fb.1.1765700000000.AbCdEfGhIjKlMnOp', $evento['user_data']['fbc']);

        $this->assertEquals(1500.5, $evento['custom_data']['value']);
        $this->assertSame('ARS', $evento['custom_data']['currency']);
        $this->assertSame(['4321'], array_map('strval', $evento['custom_data']['content_ids']));

        $this->afirmar_token_bien_enviado($pedidos[0], self::$TOKEN_DE_PRUEBA);
    }

    /**
     * El camino REAL de producción: la SPA manda el evento con `navigator.sendBeacon` y un Blob
     * `text/plain;charset=UTF-8` (así evita el preflight de CORS durante pagehide, igual que el tracking de
     * compradores: ver `TransporteDelLoteTest`). Laravel no parsea ese cuerpo, así que el relé tiene que leer
     * el JSON crudo. Con el cuerpo en text/plain el resultado es el mismo que con JSON.
     */
    public function test_el_cuerpo_del_beacon_en_text_plain_se_parsea_igual_que_el_json()
    {
        $this->falsear_graph();

        $this->call('POST', self::RUTA, [], [], [], [
            'CONTENT_TYPE'    => 'text/plain;charset=UTF-8',
            'REMOTE_ADDR'     => self::IP_DEL_NAVEGADOR,
            'HTTP_USER_AGENT' => self::USER_AGENT_DEL_NAVEGADOR,
        ], json_encode($this->cuerpo_de_la_spa()))->assertStatus(202);

        $pedidos = $this->pedidos_a_graph();

        $this->assertCount(1, $pedidos, 'El beacon text/plain tiene que llegar a Meta igual que el JSON.');

        $evento = $this->evento_del_pedido($pedidos[0]);

        $this->assertSame('atc-0b6f1c2e-5d7a-4e0a-9d3b-2f4f8a1c7e11', $evento['event_id']);
        $this->assertSame(self::IP_DEL_NAVEGADOR, $evento['user_data']['client_ip_address']);
    }

    /**
     * El beacon no puede mandar `X-XSRF-TOKEN`: sin la excepción de CSRF para `api/meta/eventos`, todo evento
     * del navegador moriría con un 419 en producción, en silencio (sendBeacon devuelve true por haber
     * encolado). Es el mismo motivo y la misma solución que `api/buyer-tracking/*`.
     *
     * ⚠️ Ningún test HTTP puede reproducir el 419 (los tests no mandan Origin y `VerifyCsrfToken` se
     * cortocircuita con `runningUnitTests()`: ver `TransporteDelLoteTest`), por eso se fija la lista
     * `$except` del middleware. Archivo a tocar: `app/Http/Middleware/VerifyCsrfToken.php`.
     */
    public function test_la_ruta_del_rele_esta_exceptuada_del_csrf_porque_el_beacon_no_manda_token()
    {
        // Valor por defecto de la propiedad protegida `$except` (sin instanciar el middleware).
        $excepciones = (new \ReflectionClass(\App\Http\Middleware\VerifyCsrfToken::class))->getDefaultProperties()['except'];

        $cubierta = false;

        foreach ($excepciones as $patron) {
            if (Str::is($patron, 'api/meta/eventos')) {
                $cubierta = true;
            }
        }

        $this->assertTrue($cubierta, 'api/meta/eventos tiene que estar en VerifyCsrfToken::$except: el sendBeacon no manda X-XSRF-TOKEN.');
    }

    /**
     * Los otros dos eventos del navegador también salen, cada uno con su nombre y su event_id.
     *
     * @dataProvider eventos_permitidos
     */
    public function test_view_content_e_initiate_checkout_tambien_salen($nombre, $event_id)
    {
        $this->falsear_graph();

        $this->enviar_desde_el_navegador($this->cuerpo_de_la_spa(['event_name' => $nombre, 'event_id' => $event_id]))
            ->assertStatus(202);

        $pedidos = $this->pedidos_a_graph();

        $this->assertCount(1, $pedidos);

        $evento = $this->evento_del_pedido($pedidos[0]);

        $this->assertSame($nombre, $evento['event_name']);
        $this->assertSame($event_id, $evento['event_id']);
        $this->assertSame('website', $evento['action_source']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function eventos_permitidos()
    {
        return [
            'ViewContent'      => ['ViewContent', 'vc-7e1d0a52-8f35-4c1b-a0a4-3b6c9d2e5f10'],
            'InitiateCheckout' => ['InitiateCheckout', 'ic-91c4e7aa-2d58-4b3f-8e60-5a7b1c3d9e22'],
        ];
    }

    /**
     * Con un código de eventos de prueba cargado, el cuerpo lo lleva al nivel de `data` (hermano de la
     * lista de eventos), que es donde la API lo espera: así el dueño ve el evento en "Eventos de prueba"
     * de Meta.
     */
    public function test_el_codigo_de_eventos_de_prueba_va_al_nivel_de_data()
    {
        $this->configurar_meta($this->comercio->id, ['meta_capi_test_event_code' => 'TEST48213']);
        $this->falsear_graph();

        $this->enviar_desde_el_navegador($this->cuerpo_de_la_spa())->assertStatus(202);

        $pedidos = $this->pedidos_a_graph();

        $this->assertCount(1, $pedidos);

        $cuerpo = $this->cuerpo_del_pedido($pedidos[0]);

        $this->assertSame('TEST48213', $cuerpo['test_event_code'] ?? null);
        $this->assertArrayNotHasKey('test_event_code', $cuerpo['data'][0], 'El código de prueba NO va dentro del evento.');
    }

    /**
     * CA4: un Purchase NO se acepta desde el navegador. Un Purchase falso inflaría la medición y las
     * audiencias de compra: el único Purchase sale del servidor, con el pedido real.
     */
    public function test_un_purchase_desde_el_navegador_se_rechaza_con_422_y_no_sale_nada()
    {
        $this->falsear_graph();

        $respuesta = $this->enviar_desde_el_navegador($this->cuerpo_de_la_spa([
            'event_name' => 'Purchase',
            'event_id'   => 'cc-pedido-999999',
        ]));

        $respuesta->assertStatus(422);
        $respuesta->assertJsonStructure(['error']);

        $this->assertCount(0, $this->pedidos_a_graph(), 'Un Purchase falso del navegador no puede llegar a Meta.');
    }

    /**
     * Formato inválido: sin event_id, o con un evento que el relé no maneja (PageView lo manda el
     * píxel solo): 422 y nada sale.
     *
     * @dataProvider cuerpos_invalidos
     */
    public function test_un_evento_con_formato_invalido_da_422_y_no_sale_nada(array $pisar, array $quitar)
    {
        $this->falsear_graph();

        $cuerpo = $this->cuerpo_de_la_spa($pisar);

        foreach ($quitar as $clave) {
            unset($cuerpo[$clave]);
        }

        $this->enviar_desde_el_navegador($cuerpo)->assertStatus(422);

        $this->assertCount(0, $this->pedidos_a_graph());
    }

    /**
     * @return array<string, array{0: array, 1: array<int, string>}>
     */
    public static function cuerpos_invalidos()
    {
        return [
            'sin event_id'                  => [[], ['event_id']],
            'evento desconocido (PageView)' => [['event_name' => 'PageView'], []],
            'sin nombre de evento'          => [[], ['event_name']],
        ];
    }

    /**
     * CA4: con `meta_eventos_activos = 0` el relé responde 202 (el navegador no tiene por qué enterarse)
     * y no sale nada: el dueño todavía no prendió el envío.
     */
    public function test_con_los_eventos_apagados_responde_202_y_no_sale_nada()
    {
        $this->configurar_meta($this->comercio->id, ['meta_eventos_activos' => 0]);
        $this->falsear_graph();

        $this->enviar_desde_el_navegador($this->cuerpo_de_la_spa())->assertStatus(202);

        $this->assertCount(0, $this->pedidos_a_graph());
    }

    /**
     * CA4: sin token de la API de conversiones (el dueño cargó el píxel pero no el token) responde 202 y
     * no sale nada. Cubre token nulo y token vacío.
     *
     * @dataProvider tokens_ausentes
     */
    public function test_sin_token_responde_202_y_no_sale_nada($token)
    {
        $this->configurar_meta($this->comercio->id, ['meta_capi_token' => $token]);
        $this->falsear_graph();

        $this->enviar_desde_el_navegador($this->cuerpo_de_la_spa())->assertStatus(202);

        $this->assertCount(0, $this->pedidos_a_graph());
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function tokens_ausentes()
    {
        return [
            'token nulo'  => [null],
            'token vacío' => [''],
        ];
    }

    /**
     * CA6: un token que no se puede descifrar (la APP_KEY de esta tienda no es la de empresa) no manda
     * nada, no rompe (202) y el log no contiene el token: ni en claro ni el texto cifrado que está en
     * la base. Sí tiene que dejar un aviso para que alguien se entere de que el envío está caído.
     */
    public function test_un_token_que_no_se_puede_descifrar_no_manda_no_rompe_y_no_se_loguea()
    {
        $token_en_claro = 'EAAGtokenQueNoSePuedeDescifrar-E2';
        $token_cifrado  = $this->cifrar_con_otra_clave($token_en_claro);

        $this->configurar_meta($this->comercio->id, ['meta_capi_token' => $token_cifrado]);
        $this->falsear_graph();
        $this->capturar_logs_de_meta();

        $this->enviar_desde_el_navegador($this->cuerpo_de_la_spa())->assertStatus(202);

        $this->assertCount(0, $this->pedidos_a_graph(), 'Sin poder descifrar el token no se puede autenticar: no sale nada.');

        $this->afirmar_logs_sin([$token_en_claro, $token_cifrado]);
        $this->afirmar_que_se_logueo_algo_de_meta();
    }
}
