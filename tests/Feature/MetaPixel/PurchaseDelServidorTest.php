<?php

namespace Tests\Feature\MetaPixel;

use App\Cart;
use App\Http\Controllers\MercadoPagoController;
use App\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\TarjetaMercadoPago\ArmaCobroConTarjeta;
use Tests\TestCase;

/**
 * El Purchase del SERVIDOR hacia la API de conversiones de Meta (misión meta-campanas-agente, ETAPA
 * E2: criterios E2-CA5 y E2-CA6).
 *
 * ── Qué fija ──────────────────────────────────────────────────────────────────────────────────
 *
 * El Purchase no sale del navegador (se rechaza en `POST /api/meta/eventos`): lo manda tienda-api con
 * el pedido real, para que no dependa de que el comprador llegue a la página de gracias ni de un
 * bloqueador de anuncios.
 *
 *  - Pedido nuevo (`POST /api/orders` real, con la sesión del comprador): un único `Purchase` con
 *    `event_id = cc-pedido-<id>` (determinista: es el mismo que usa el píxel del navegador en la
 *    página de gracias, así Meta los deduplica), `custom_data.value = orders.total`, `em` y `ph` del
 *    comprador en SHA-256 (los valores de E1-CA15 con el comprador Juan) y marca
 *    `orders.meta_purchase_enviado_at`.
 *  - Un único Purchase por pedido aunque el webhook de Mercado Pago llegue varias veces: la marca es
 *    el candado (`UPDATE … WHERE meta_purchase_enviado_at IS NULL`).
 *  - Checkout Pro: el pedido se crea ANTES de pagar. Mientras el pago está pendiente no sale nada; lo
 *    manda el webhook cuando el pago pasa a `approved`, y sólo una vez.
 *  - Apagado (`meta_eventos_activos = 0`) o sin token: no sale nada y el pedido se crea igual.
 *  - CA6: token que no se puede descifrar: no sale nada, el pedido responde 201 igual y el log no
 *    contiene el token.
 *
 * ── Configuración que fijan estos tests ───────────────────────────────────────────────────────
 *
 *  - `config('services.meta.graph_version')` = `v24.0`.
 *  - El campo opcional `meta: {fbp, fbc, event_source_url}` en el cuerpo de `POST /api/orders`
 *    (E2.3): si viene, `fbp`/`fbc` van a `user_data` y la URL a `event_source_url`. Una SPA vieja que
 *    no lo manda también dispara el Purchase.
 *  - Del lado de `em`/`ph`: `em` = [sha256('juan@mail.com')]; `ph` contiene el hash de
 *    `5493444123456` y, como mucho, el de la variante sin 9 `543444123456` (nada más).
 *
 * El webhook de Mercado Pago llega desde los servidores de MP, no desde el navegador del comprador:
 * en ese Purchase NO se asume IP ni user agent (hoy el pedido no los guarda; el contrato E2.3 no suma
 * columnas para eso). Ojo de la implementación: Meta pide `client_user_agent` con `action_source=website`.
 *
 * Mercado Pago y Meta se falsean con `Http::fake()`; lo demás lo frena `HttpFactorySinSalida`.
 */
class PurchaseDelServidorTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCobroConTarjeta;
    use ConMetaFalseado;

    /** Id de pago con la magnitud real de los de Mercado Pago (12 dígitos). */
    const PAYMENT_ID = 125733412876;

    /** IP y user agent con los que "llega" el pedido del comprador. */
    const IP_DEL_COMPRADOR = '203.0.113.77';
    const USER_AGENT_DEL_COMPRADOR = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) TestMeta/2.0';

    /** @var array El pago que devuelve la API de Mercado Pago (lo cambia cada test). */
    private $pago_de_mp = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->armarCobroConTarjeta();

        // El comprador del escenario es Juan (E1-CA15): sus hashes están fijados en el PLAN.
        $this->comprador->update(['email' => 'Juan@Mail.COM', 'phone' => '03444 15-123456']);

        $this->configurar_meta($this->comercio->id);
    }

    protected function tearDown(): void
    {
        $this->olvidarCuotas();

        parent::tearDown();
    }

    /**
     * Falsea Meta y Mercado Pago. El pago de MP sale de `$this->pago_de_mp`, que el test cambia entre
     * una notificación y otra (pendiente → aprobado).
     *
     * @return void
     */
    private function falsear_meta_y_mercado_pago()
    {
        $this->falsear_graph([
            MercadoPagoController::API_PAGOS.'*' => function (Request $pedido) {
                return Http::response($this->pago_de_mp, 200);
            },
        ]);
    }

    /**
     * Crea el pedido de verdad por `POST /api/orders` con el carrito del comprador en la sesión, como
     * lo hace la SPA, desde un navegador con IP y user agent conocidos.
     *
     * @param \App\PaymentMethod $metodo Método de pago del carrito.
     * @param array $extra Campos extra del cuerpo (por ejemplo `meta`).
     * @return array{0: \Illuminate\Testing\TestResponse, 1: \App\Cart}
     */
    private function pedir_pedido(\App\PaymentMethod $metodo, array $extra = [])
    {
        $cart = $this->carritoDeTarjeta(false, $metodo);

        $respuesta = $this->sesionDelComprador($cart)
            ->withServerVariables(['REMOTE_ADDR' => self::IP_DEL_COMPRADOR])
            ->withHeaders(['User-Agent' => self::USER_AGENT_DEL_COMPRADOR])
            ->postJson('/api/orders', array_merge([
                'cart_id'     => $cart->id,
                'commerce_id' => $this->comercio->id,
                'address'     => 'San Martin 100',
            ], $extra));

        return [$respuesta, $cart];
    }

    /**
     * El pedido más nuevo del comercio.
     *
     * @return \App\Order
     */
    private function ultimo_pedido()
    {
        $pedido = Order::where('user_id', $this->comercio->id)->orderBy('id', 'DESC')->first();

        $this->assertNotNull($pedido, 'El pedido tiene que haberse creado: si no, no se probó nada.');

        return $pedido;
    }

    /**
     * Mercado Pago avisa por webhook del pago de ese carrito, con el estado que tenga `$this->pago_de_mp`.
     *
     * @param \App\Cart $cart
     * @param string $estado `approved`, `pending`, `rejected`.
     * @return \Illuminate\Testing\TestResponse
     */
    private function notificar_pago(Cart $cart, $estado)
    {
        // `transaction_amount` distinto del total del pedido: el value del Purchase tiene que ser orders.total.
        $this->pago_de_mp = [
            'id'                 => self::PAYMENT_ID,
            'status'             => $estado,
            'status_detail'      => $estado === 'approved' ? 'accredited' : 'pending_waiting_payment',
            'transaction_amount' => 5,
            'installments'       => 1,
            'payment_type_id'    => 'account_money',
            'payment_method_id'  => 'account_money',
            'external_reference' => (string) $cart->id,
            'metadata'           => ['cart_id' => $cart->id, 'commerce_id' => $this->comercio->id],
        ];

        return $this->postJson(
            '/api/mercado-pago/webhook?commerce_id='.$this->comercio->id.'&type=payment&data.id='.self::PAYMENT_ID,
            ['type' => 'payment', 'data' => ['id' => (string) self::PAYMENT_ID]]
        );
    }

    /**
     * Los hashes de `user_data` del comprador Juan, comunes a todos los Purchase.
     *
     * @param array $evento El evento enviado a Meta.
     * @return void
     */
    private function afirmar_datos_hasheados_de_juan(array $evento)
    {
        $this->assertSame([self::$HASH_EMAIL_JUAN], $evento['user_data']['em'], 'em = SHA-256 del mail normalizado (minúsculas, sin espacios).');

        $this->assertContains(self::$HASH_TELEFONO_JUAN, $evento['user_data']['ph'], 'ph = SHA-256 de 5493444123456.');

        foreach ($evento['user_data']['ph'] as $hash) {
            $this->assertContains($hash, [self::$HASH_TELEFONO_JUAN, self::$HASH_TELEFONO_JUAN_SIN_9], 'ph sólo puede tener el teléfono con 9 y la variante sin 9.');
        }
    }

    /**
     * Ningún dato del comprador viaja en claro: ni el mail ni los dígitos del teléfono.
     *
     * @param \Illuminate\Http\Client\Request $pedido
     * @return void
     */
    private function afirmar_sin_datos_en_claro(Request $pedido)
    {
        $crudo = strtolower($pedido->body());

        foreach (['juan@mail', 'mail.com', '3444123456', '344415123456', '123456'] as $en_claro) {
            $this->assertStringNotContainsString($en_claro, $crudo, 'Dato personal en claro en el pedido a Meta: '.$en_claro);
        }
    }

    /**
     * CA5: un pedido nuevo manda UN Purchase con el event_id determinista, el total del pedido, el mail
     * y el teléfono hasheados, IP y user agent del comprador y los datos del navegador (fbp, fbc, URL),
     * y deja marcado `meta_purchase_enviado_at`.
     */
    public function test_un_pedido_nuevo_manda_un_purchase_con_el_total_y_los_datos_hasheados()
    {
        $this->falsear_meta_y_mercado_pago();

        list($respuesta) = $this->pedir_pedido($this->metodo_efectivo, ['meta' => [
            'fbp'              => 'fb.1.1765700000000.1234567890',
            'fbc'              => 'fb.1.1765700000000.AbCdEfGhIjKlMnOp',
            'event_source_url' => 'https://tienda.test/finalizar-compra',
        ]]);

        $respuesta->assertStatus(201);

        $pedido = $this->ultimo_pedido();
        $this->assertSame((int) $pedido->id, (int) $respuesta->json('order_id'));
        $this->assertGreaterThan(0, (float) $pedido->total, 'Fixture: el pedido tiene que tener un total para que el value signifique algo.');

        $pedidos = $this->pedidos_a_graph();

        $this->assertCount(1, $pedidos, 'Un pedido nuevo = un único pedido a Meta.');
        $this->assertSame(
            'https://graph.facebook.com/v24.0/'.self::$PIXEL_DE_PRUEBA.'/events',
            strtok($pedidos[0]->url(), '?')
        );

        $evento = $this->evento_del_pedido($pedidos[0]);

        $this->assertSame('Purchase', $evento['event_name']);
        $this->assertSame('cc-pedido-'.$pedido->id, $evento['event_id']);
        $this->assertSame('website', $evento['action_source']);
        $this->assertSame('https://tienda.test/finalizar-compra', $evento['event_source_url']);
        $this->assertEquals((float) $pedido->total, (float) $evento['custom_data']['value'], 'value = orders.total.');
        $this->assertSame('ARS', $evento['custom_data']['currency']);

        $this->afirmar_datos_hasheados_de_juan($evento);
        $this->assertSame(self::IP_DEL_COMPRADOR, $evento['user_data']['client_ip_address']);
        $this->assertSame(self::USER_AGENT_DEL_COMPRADOR, $evento['user_data']['client_user_agent']);
        $this->assertSame('fb.1.1765700000000.1234567890', $evento['user_data']['fbp']);
        $this->assertSame('fb.1.1765700000000.AbCdEfGhIjKlMnOp', $evento['user_data']['fbc']);

        $this->afirmar_token_bien_enviado($pedidos[0], self::$TOKEN_DE_PRUEBA);
        $this->afirmar_sin_datos_en_claro($pedidos[0]);

        $this->assertNotNull($pedido->meta_purchase_enviado_at, 'El pedido queda marcado: es el candado de un solo Purchase.');
    }

    /**
     * Compatibilidad: una tienda-spa vieja no manda el campo `meta` y el Purchase del servidor sale
     * igual (sin fbp/fbc).
     */
    public function test_una_spa_vieja_sin_el_campo_meta_dispara_el_purchase_igual()
    {
        $this->falsear_meta_y_mercado_pago();

        list($respuesta) = $this->pedir_pedido($this->metodo_efectivo);

        $respuesta->assertStatus(201);

        $pedido  = $this->ultimo_pedido();
        $pedidos = $this->pedidos_a_graph();

        $this->assertCount(1, $pedidos);

        $evento = $this->evento_del_pedido($pedidos[0]);

        $this->assertSame('cc-pedido-'.$pedido->id, $evento['event_id']);
        $this->assertSame('Purchase', $evento['event_name']);
        $this->assertArrayNotHasKey('fbp', $evento['user_data'], 'Sin el campo meta no hay fbp que mandar.');
        $this->assertNotNull($pedido->meta_purchase_enviado_at);
    }

    /**
     * CA5: el webhook de Mercado Pago aprobado del MISMO pedido no manda un segundo Purchase, llegue
     * una vez o tres (Mercado Pago reintenta): el pedido ya está marcado.
     */
    public function test_el_webhook_aprobado_del_mismo_pedido_no_manda_un_segundo_purchase()
    {
        $this->falsear_meta_y_mercado_pago();

        list($respuesta, $cart) = $this->pedir_pedido($this->metodo_efectivo);

        $respuesta->assertStatus(201);
        $this->assertCount(1, $this->pedidos_a_graph(), 'Precondición: el pedido ya mandó su Purchase.');

        for ($intento = 1; $intento <= 3; $intento++) {
            $this->notificar_pago($cart, 'approved')->assertStatus(200)->assertJson(['ok' => true]);
        }

        $this->assertSame(
            self::PAYMENT_ID,
            (int) $this->ultimo_pedido()->payment_id,
            'Precondición: el webhook sí se procesó y le anotó el pago al pedido.'
        );
        $this->assertCount(1, $this->pedidos_a_graph(), 'Tres webhooks aprobados no pueden duplicar el Purchase.');
    }

    /**
     * CA5: Checkout Pro crea el pedido ANTES de pagar. Mientras el pago no está aprobado (pedido
     * recién creado, webhook pendiente) no sale nada; el webhook aprobado manda UN Purchase con el
     * total del pedido (no el monto del pago) y los datos hasheados, y los reintentos no lo duplican.
     */
    public function test_checkout_pro_pendiente_no_manda_nada_hasta_el_webhook_aprobado_que_manda_uno()
    {
        $this->falsear_meta_y_mercado_pago();

        // El pedido se crea con Checkout Pro elegido y sin pago todavía.
        list($respuesta, $cart) = $this->pedir_pedido($this->metodo_mp);

        $respuesta->assertStatus(201);

        $pedido = $this->ultimo_pedido();

        $this->assertCount(0, $this->pedidos_a_graph(), 'Checkout Pro pendiente: el pago todavía no ocurrió, no hay compra que informar.');
        $this->assertNull($pedido->meta_purchase_enviado_at);

        // Mercado Pago avisa que el pago está pendiente: tampoco sale nada.
        $this->notificar_pago($cart, 'pending')->assertStatus(200);
        $this->assertCount(0, $this->pedidos_a_graph(), 'Un pago pendiente no es una compra.');

        // Y un pago rechazado, tampoco.
        $this->notificar_pago($cart, 'rejected')->assertStatus(200);
        $this->assertCount(0, $this->pedidos_a_graph(), 'Un pago rechazado no es una compra.');
        $this->assertNull($pedido->fresh()->meta_purchase_enviado_at);

        // Llega el pago aprobado: sale UN Purchase.
        $this->notificar_pago($cart, 'approved')->assertStatus(200)->assertJson(['ok' => true]);

        $pedidos = $this->pedidos_a_graph();

        $this->assertCount(1, $pedidos, 'El webhook aprobado manda el Purchase.');

        $evento = $this->evento_del_pedido($pedidos[0]);

        $this->assertSame('Purchase', $evento['event_name']);
        $this->assertSame('cc-pedido-'.$pedido->id, $evento['event_id']);
        $this->assertEquals((float) $pedido->total, (float) $evento['custom_data']['value'], 'value = orders.total, no el transaction_amount del pago.');
        $this->assertNotEquals(5.0, (float) $evento['custom_data']['value'], 'Fixture: el monto del pago difiere del total del pedido a propósito.');
        $this->assertSame('ARS', $evento['custom_data']['currency']);
        $this->afirmar_datos_hasheados_de_juan($evento);
        $this->afirmar_token_bien_enviado($pedidos[0], self::$TOKEN_DE_PRUEBA);
        $this->afirmar_sin_datos_en_claro($pedidos[0]);
        $this->assertNotNull($pedido->fresh()->meta_purchase_enviado_at);

        // Mercado Pago reintenta dos veces más: sigue siendo un solo Purchase.
        $this->notificar_pago($cart, 'approved')->assertStatus(200);
        $this->notificar_pago($cart, 'approved')->assertStatus(200);

        $this->assertCount(1, $this->pedidos_a_graph(), 'Un solo Purchase por pedido aunque el webhook llegue tres veces.');
    }

    /**
     * Con los eventos apagados, o sin token, un pedido se crea igual y no sale nada a Meta ni se marca.
     *
     * @dataProvider configuraciones_que_no_mandan
     */
    public function test_apagado_o_sin_token_el_pedido_se_crea_y_no_sale_nada(array $cambios)
    {
        $this->configurar_meta($this->comercio->id, $cambios);
        $this->falsear_meta_y_mercado_pago();

        list($respuesta) = $this->pedir_pedido($this->metodo_efectivo);

        $respuesta->assertStatus(201);

        $this->assertCount(0, $this->pedidos_a_graph());
        $this->assertNull($this->ultimo_pedido()->meta_purchase_enviado_at, 'Sin envío no hay marca: si el dueño prende el envío más tarde, el candado no puede estar gastado.');

        // Control positivo: sin esto el test pasaría igual con el envío sin construir. Con la configuración completa,
        // el pedido siguiente SÍ manda su Purchase: lo que lo frenó recién fue la configuración, no una ausencia.
        $this->configurar_meta($this->comercio->id);

        list($segunda) = $this->pedir_pedido($this->metodo_efectivo);

        $segunda->assertStatus(201);
        $this->assertCount(1, $this->pedidos_a_graph(), 'Control positivo: con el envío prendido y el token cargado el pedido manda su Purchase.');
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function configuraciones_que_no_mandan()
    {
        return [
            'eventos apagados' => [['meta_eventos_activos' => 0]],
            'sin token'        => [['meta_capi_token' => null]],
            'sin píxel'        => [['meta_pixel_id' => null]],
        ];
    }

    /**
     * CA6: un token que no se puede descifrar no manda nada, NO rompe el pedido (201 igual, con su
     * order_id) y el log no contiene el token (ni en claro ni cifrado). Vale para el pedido nuevo y
     * para el webhook de Checkout Pro.
     */
    public function test_un_token_que_no_se_puede_descifrar_no_rompe_el_pedido_ni_se_loguea()
    {
        $token_en_claro = 'EAAGtokenQueNoSePuedeDescifrar-E2';
        $token_cifrado  = $this->cifrar_con_otra_clave($token_en_claro);

        $this->configurar_meta($this->comercio->id, ['meta_capi_token' => $token_cifrado]);
        $this->falsear_meta_y_mercado_pago();
        $this->capturar_logs_de_meta();

        // Pedido nuevo (efectivo): crea el pedido y no manda nada.
        list($respuesta) = $this->pedir_pedido($this->metodo_efectivo);

        $respuesta->assertStatus(201);
        $respuesta->assertJsonStructure(['order_id']);
        $this->assertSame((int) $this->ultimo_pedido()->id, (int) $respuesta->json('order_id'));

        // Checkout Pro: el webhook aprobado tampoco manda nada ni se rompe.
        list($respuesta_mp, $cart_mp) = $this->pedir_pedido($this->metodo_mp);

        $respuesta_mp->assertStatus(201);
        $this->notificar_pago($cart_mp, 'approved')->assertStatus(200)->assertJson(['ok' => true]);

        $this->assertCount(0, $this->pedidos_a_graph(), 'Sin poder descifrar el token no sale ningún evento.');

        $this->afirmar_logs_sin([$token_en_claro, $token_cifrado]);
        $this->afirmar_que_se_logueo_algo_de_meta();
    }
}
