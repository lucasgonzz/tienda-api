<?php

namespace Tests\Feature\MetaPixel;

use App\Cart;
use App\Http\Controllers\MercadoPagoController;
use App\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\TarjetaMercadoPago\ArmaCobroConTarjeta;
use Tests\TestCase;

/**
 * El Purchase del webhook de Checkout Pro aprobado sale con los datos del NAVEGADOR del comprador, guardados en
 * `orders.meta_datos_navegador` al crear el pedido (misión meta-campanas-agente, ETAPA E2, enmienda 14).
 *
 * Por qué importa: el webhook llega desde los servidores de Mercado Pago, no desde el navegador del comprador. Meta
 * exige `client_user_agent` con `action_source=website`, y el único lugar de donde el webhook puede sacarlo (y la
 * IP, fbp, fbc y la URL) es la columna que el POST del pedido llenó. Si el webhook usara la IP o el user agent de
 * SU propia request, Meta recibiría los de Mercado Pago y la atribución se rompería.
 *
 * El test: crea el pedido de Checkout Pro desde un navegador con IP y user agent conocidos (no manda nada, está
 * pendiente), PISA la columna con valores distintos y reconocibles (así se prueba que el valor sale de la columna y
 * no de otro lado) y dispara el webhook aprobado desde "otro servidor" con IP y user agent propios. Es un archivo
 * nuevo: no modifica ningún test de aceptación.
 */
class PurchaseDelWebhookUsaDatosDelNavegadorTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCobroConTarjeta;
    use ConMetaFalseado;

    /** Id de pago con la magnitud real de los de Mercado Pago. */
    const PAYMENT_ID = 125733412877;

    /** IP y user agent del navegador del comprador cuando creó el pedido. */
    const IP_DEL_COMPRADOR = '203.0.113.77';
    const USER_AGENT_DEL_COMPRADOR = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) TestMeta/2.0';

    /** IP y user agent con los que llega el webhook: son los de Mercado Pago y NO deben salir hacia Meta. */
    const IP_DEL_WEBHOOK = '198.51.100.5';
    const USER_AGENT_DEL_WEBHOOK = 'MercadoPago-Webhook/1.0';

    /** @var array El pago que devuelve la API de Mercado Pago. */
    private $pago_de_mp = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->armarCobroConTarjeta();
        $this->comprador->update(['email' => 'Juan@Mail.COM', 'phone' => '03444 15-123456']);
        $this->configurar_meta($this->comercio->id);
    }

    protected function tearDown(): void
    {
        $this->olvidarCuotas();

        parent::tearDown();
    }

    /**
     * Webhook aprobado de Checkout Pro: el Purchase sale con el user agent, la IP, el fbp, el fbc y la URL que
     * quedaron en `orders.meta_datos_navegador`, no con los de la request del webhook.
     */
    public function test_el_purchase_del_webhook_usa_los_datos_del_navegador_guardados_en_el_pedido()
    {
        $this->falsear_graph([
            MercadoPagoController::API_PAGOS.'*' => function (Request $pedido) {
                return Http::response($this->pago_de_mp, 200);
            },
        ]);

        // El pedido de Checkout Pro se crea antes de pagar, desde el navegador del comprador.
        $cart = $this->carritoDeTarjeta(false, $this->metodo_mp);

        $this->sesionDelComprador($cart)
            ->withServerVariables(['REMOTE_ADDR' => self::IP_DEL_COMPRADOR])
            ->withHeaders(['User-Agent' => self::USER_AGENT_DEL_COMPRADOR])
            ->postJson('/api/orders', [
                'cart_id'     => $cart->id,
                'commerce_id' => $this->comercio->id,
                'address'     => 'San Martin 100',
                'meta'        => ['fbp' => 'fb.1.1765700000000.9081726354', 'event_source_url' => 'https://tienda.test/finalizar-compra'],
            ])
            ->assertStatus(201);

        $pedido = Order::where('user_id', $this->comercio->id)->orderBy('id', 'DESC')->first();

        $this->assertNotNull($pedido);
        $this->assertCount(0, $this->pedidos_a_graph(), 'Checkout Pro pendiente: todavía no hay compra que informar.');

        // El POST del pedido dejó los datos del navegador en la columna (enmienda 14).
        $guardados = json_decode((string) DB::table('orders')->where('id', $pedido->id)->value('meta_datos_navegador'), true);

        $this->assertSame(self::IP_DEL_COMPRADOR, $guardados['client_ip_address']);
        $this->assertSame(self::USER_AGENT_DEL_COMPRADOR, $guardados['client_user_agent']);

        // Se pisa la columna con valores propios de este test: lo que salga a Meta tiene que venir DE LA COLUMNA.
        DB::table('orders')->where('id', $pedido->id)->update(['meta_datos_navegador' => json_encode([
            'client_ip_address' => '192.0.2.44',
            'client_user_agent' => 'AgenteGuardadoEnElPedido/9.9',
            'fbp'               => 'fb.1.1765700000000.5550001112',
            'fbc'               => 'fb.1.1765700000000.CodigoDeClic',
            'event_source_url'  => 'https://tienda.test/pagina-guardada',
        ])]);

        // Mercado Pago avisa el pago aprobado desde sus servidores (IP y user agent propios).
        $this->pago_de_mp = [
            'id'                 => self::PAYMENT_ID,
            'status'             => 'approved',
            'status_detail'      => 'accredited',
            'transaction_amount' => 5,
            'installments'       => 1,
            'payment_type_id'    => 'account_money',
            'payment_method_id'  => 'account_money',
            'external_reference' => (string) $cart->id,
            'metadata'           => ['cart_id' => $cart->id, 'commerce_id' => $this->comercio->id],
        ];

        $this->withServerVariables(['REMOTE_ADDR' => self::IP_DEL_WEBHOOK])
            ->withHeaders(['User-Agent' => self::USER_AGENT_DEL_WEBHOOK])
            ->postJson(
                '/api/mercado-pago/webhook?commerce_id='.$this->comercio->id.'&type=payment&data.id='.self::PAYMENT_ID,
                ['type' => 'payment', 'data' => ['id' => (string) self::PAYMENT_ID]]
            )
            ->assertStatus(200)
            ->assertJson(['ok' => true]);

        $pedidos = $this->pedidos_a_graph();

        $this->assertCount(1, $pedidos, 'El webhook aprobado manda el Purchase.');

        $evento = $this->evento_del_pedido($pedidos[0]);

        $this->assertSame('Purchase', $evento['event_name']);
        $this->assertSame('cc-pedido-'.$pedido->id, $evento['event_id']);
        $this->assertSame('AgenteGuardadoEnElPedido/9.9', $evento['user_data']['client_user_agent'], 'Meta exige client_user_agent con action_source=website: sale del pedido.');
        $this->assertSame('192.0.2.44', $evento['user_data']['client_ip_address']);
        $this->assertSame('fb.1.1765700000000.5550001112', $evento['user_data']['fbp']);
        $this->assertSame('fb.1.1765700000000.CodigoDeClic', $evento['user_data']['fbc']);
        $this->assertSame('https://tienda.test/pagina-guardada', $evento['event_source_url']);

        // Y nada del webhook ni del navegador original: ni la IP ni el user agent de Mercado Pago.
        $crudo = $pedidos[0]->body();
        $this->assertStringNotContainsString(self::USER_AGENT_DEL_WEBHOOK, $crudo);
        $this->assertStringNotContainsString(self::IP_DEL_WEBHOOK, $crudo);
    }
}
