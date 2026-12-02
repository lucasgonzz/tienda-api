<?php

namespace Tests\Feature\TarjetaMercadoPago;

use App\Cart;
use App\Jobs\BroadcastOrderCreated;
use App\Jobs\SendOrderEmails;
use App\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * La tarjeta unificada (mision `tienda-tarjeta-unificada`, 02/12/2026): un solo metodo «Tarjeta Mercado
 * Pago» con planes de cuotas atiende credito y debito. El comprador carga UNA tarjeta en un solo Brick; la
 * SPA detecta el tipo y, si es credito, ofrece las cuotas del servidor.
 *
 * ── Contrato que fijan estos tests ─────────────────────────────────────────────────────────────
 *
 *  - `GET /api/payment-methods/{commerce_id}` marca `tarjeta_unificada: true` SOLO en la fila cuando el
 *    comercio tiene UNA unica fila de tipo `Tarjeta Mercado Pago`. Con varias (cuentas o condiciones
 *    antiguas) ninguna se marca y todo queda como antes (legacy). No hay migracion, env ni renombre:
 *    la misma fila, la misma `public_key` y las demas filas intactas.
 *  - `POST /api/mercado-pago/tarjeta/pagar` en un comercio unificado acepta la etiqueta INFORMATIVA y
 *    opcional `tarjeta.payment_type_id` (la SPA la saca de `getAdditionalData` del Brick). Si la etiqueta
 *    no es `credit_card` y las cuotas son > 1, rechaza 422 ANTES de cobrar. La etiqueta no es autoridad:
 *    la autoridad es la respuesta de installments del proveedor, que ademas no puede autorizar si la fila
 *    trae un tipo explicito `debit_card` / `prepaid_card`. Una respuesta sin tipo (fixtures legacy) sigue
 *    autorizando como siempre.
 *  - El tipo del pago aprobado (`credit_card` / `debit_card`) queda en `orders.medio_de_pago_cobrado`.
 *
 * Mercado Pago esta falseado por URL (`falsearMercadoPago()`): nada sale a la red y no hay datos reales.
 */
class TarjetaUnificadaTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCobroConTarjeta;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendOrderEmails::class, BroadcastOrderCreated::class]);

        $this->armarCobroConTarjeta();
    }

    protected function tearDown(): void
    {
        $this->olvidarCuotas();

        parent::tearDown();
    }

    /**
     * Una fila de la lista publicada por id.
     *
     * @param array $metodos `payment_methods` de la respuesta.
     * @param int $id
     * @return array|null
     */
    private function filaPorId(array $metodos, $id)
    {
        foreach ($metodos as $fila) {
            if ((int) $fila['id'] === (int) $id) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * Guion de un pago aprobado de este carrito, con el tipo y las cuotas pedidos.
     *
     * @param \App\Cart $cart
     * @param array $campos Pisa el pago.
     * @return void
     */
    private function aprobarElPago(Cart $cart, array $campos = [])
    {
        $this->falsearMercadoPago(['pagos' => [$this->respuestaDeMp($this->pagoDeMp($cart, $campos), 201)]]);
    }

    /**
     * Una respuesta de installments cuya fila trae el tipo indicado (o ninguno si es null).
     *
     * @param string|null $tipo `credit_card`, `debit_card`, `prepaid_card` o null (fixture legacy sin tipo).
     * @param array $tasas Mapa cuotas => installment_rate.
     * @return array Respuesta de guion.
     */
    private function installmentsDeTipo($tipo, array $tasas = [1 => 0, 3 => 0, 6 => 0])
    {
        $medios = $this->respuestaDeInstallments($tasas);

        if (is_null($tipo)) {
            unset($medios[0]['payment_type_id']);
        } else {
            $medios[0]['payment_type_id'] = $tipo;
        }

        return $this->respuestaDeMp($medios);
    }

    /*
    |---------------------------------------------------------------------------------------------
    | El marcador en la lista publica
    |---------------------------------------------------------------------------------------------
    */

    /**
     * Con una unica fila de tarjeta se marca: misma fila, misma public_key, sin token, y las demas intactas.
     */
    public function test_con_una_sola_fila_de_tarjeta_se_marca_unificada_y_deja_todo_igual()
    {
        $respuesta = $this->getJson('/api/payment-methods/'.$this->comercio->id)->assertStatus(200);
        $metodos   = $respuesta->json('payment_methods');

        $tarjeta = $this->filaPorId($metodos, $this->metodo_tarjeta->id);

        $this->assertNotNull($tarjeta, 'La fila de tarjeta sigue siendo la misma.');
        $this->assertTrue($tarjeta['tarjeta_unificada'] ?? false, 'La unica fila de tarjeta se marca tarjeta_unificada:true.');
        $this->assertSame('TEST-PK-C', $tarjeta['public_key']);
        $this->assertSame([
            ['cantidad_cuotas' => 3, 'recargo' => '10.00'],
            ['cantidad_cuotas' => 6, 'recargo' => '20.00'],
        ], $tarjeta['cuotas_disponibles']);
        $this->assertStringNotContainsString('TEST-AT-C', $respuesta->getContent());

        // Las demas filas, intactas y sin marca.
        $transferencia = $this->filaPorId($metodos, $this->metodo_transferencia->id);
        $this->assertNotNull($transferencia);
        $this->assertEquals(10.0, (float) $transferencia['discount']);
        $this->assertNotTrue($transferencia['tarjeta_unificada'] ?? false);

        $checkout_pro = $this->filaPorId($metodos, $this->metodo_mp->id);
        $this->assertNotNull($checkout_pro);
        $this->assertNotTrue($checkout_pro['tarjeta_unificada'] ?? false, 'Checkout Pro no es la tarjeta unificada.');
    }

    /**
     * Con varias filas de tarjeta (cuentas o condiciones antiguas) ninguna se marca: queda el comportamiento legacy.
     */
    public function test_con_varias_filas_de_tarjeta_ninguna_se_marca_y_queda_legacy()
    {
        $otra = $this->metodoDeTarjeta($this->comercio, $this->metodo_cc_id);
        $otra->name = 'Tarjeta de débito (legacy)';
        $otra->save();

        $metodos = $this->getJson('/api/payment-methods/'.$this->comercio->id)->assertStatus(200)->json('payment_methods');

        foreach ([$this->metodo_tarjeta->id, $otra->id] as $id) {
            $fila = $this->filaPorId($metodos, $id);

            $this->assertNotNull($fila, 'Las dos filas legacy se siguen publicando.');
            $this->assertNotTrue($fila['tarjeta_unificada'] ?? false, 'Con mas de una fila de tarjeta no se unifica.');
            $this->assertSame('TEST-PK-C', $fila['public_key']);
        }
    }

    /**
     * Una tarjeta de OTRO comercio no cuenta para decidir si este comercio es unificado.
     */
    public function test_las_filas_de_tarjeta_de_otro_comercio_no_cuentan()
    {
        $this->metodoDeTarjeta($this->comercioConTienda(), $this->metodo_cc_id);

        $metodos = $this->getJson('/api/payment-methods/'.$this->comercio->id)->assertStatus(200)->json('payment_methods');
        $tarjeta = $this->filaPorId($metodos, $this->metodo_tarjeta->id);

        $this->assertTrue($tarjeta['tarjeta_unificada'] ?? false);
    }

    /*
    |---------------------------------------------------------------------------------------------
    | Cuotas con una tarjeta que no es de credito
    |---------------------------------------------------------------------------------------------
    */

    /**
     * Cliente unificado: etiqueta de debito + 3 cuotas -> 422 sin cobrar.
     */
    public function test_etiqueta_de_debito_con_cuotas_se_rechaza_antes_de_cobrar()
    {
        $cart = $this->carritoDeTarjeta(true);
        $this->aprobarElPago($cart);

        $this->pagarConTarjeta($cart, ['tarjeta' => ['payment_type_id' => 'debit_card']])
            ->assertStatus(422)
            ->assertJsonStructure(['codigo', 'message']);

        $this->assertCount(0, $this->cobrosAMp(), 'Una tarjeta de debito no cobra en cuotas.');
        $this->assertSame(0, $this->pedidosDelComercio());
    }

    /**
     * Lo mismo para una prepaga (cualquier tipo que no sea credito).
     */
    public function test_etiqueta_prepaga_con_cuotas_se_rechaza_antes_de_cobrar()
    {
        $cart = $this->carritoDeTarjeta(true);
        $this->aprobarElPago($cart);

        $this->pagarConTarjeta($cart, ['tarjeta' => ['payment_type_id' => 'prepaid_card']])->assertStatus(422);

        $this->assertCount(0, $this->cobrosAMp());
        $this->assertSame(0, $this->pedidosDelComercio());
    }

    /**
     * La etiqueta es informativa: aunque diga credito, si el proveedor tipifica la fila como debito
     * (3 cuotas sin interes incluidas) NO autoriza el POST.
     */
    public function test_installments_con_tipo_debito_y_tres_tasas_no_autoriza_el_cobro()
    {
        $cart = $this->carritoDeTarjeta(true);

        $this->falsearMercadoPago([
            'pagos'        => [$this->respuestaDeMp($this->pagoDeMp($cart), 201)],
            'installments' => $this->installmentsDeTipo('debit_card'),
        ]);

        $this->pagarConTarjeta($cart, ['tarjeta' => ['payment_type_id' => 'credit_card']])->assertStatus(422);

        $this->assertCount(0, $this->cobrosAMp(), 'Una fila de debito en installments no autoriza cuotas.');
        $this->assertSame(0, $this->pedidosDelComercio());
    }

    /**
     * Idem con una fila prepaga, y sin etiqueta del Brick (la autoridad es el proveedor).
     */
    public function test_installments_con_tipo_prepago_no_autoriza_el_cobro_aunque_no_haya_etiqueta()
    {
        $cart = $this->carritoDeTarjeta(true);

        $this->falsearMercadoPago([
            'pagos'        => [$this->respuestaDeMp($this->pagoDeMp($cart), 201)],
            'installments' => $this->installmentsDeTipo('prepaid_card'),
        ]);

        $this->pagarConTarjeta($cart)->assertStatus(422);

        $this->assertCount(0, $this->cobrosAMp());
    }

    /**
     * Credito valido: etiqueta credit_card + installments credit_card -> cobra en 3 cuotas y queda `credit_card`.
     */
    public function test_credito_valido_cobra_en_cuotas_y_persiste_credit_card()
    {
        $cart = $this->carritoDeTarjeta(true);

        $this->falsearMercadoPago([
            'pagos'        => [$this->respuestaDeMp($this->pagoDeMp($cart), 201)],
            'installments' => $this->installmentsDeTipo('credit_card'),
        ]);

        $respuesta = $this->pagarConTarjeta($cart, ['tarjeta' => ['payment_type_id' => 'credit_card']])->assertStatus(201);

        $this->assertCount(1, $this->cobrosAMp());
        $this->assertEqualsWithDelta(126500.0, (float) $this->cobrosAMp()[0]['body']['transaction_amount'], 0.001);

        $pedido = Order::findOrFail((int) $respuesta->json('order_id'));
        $this->assertSame(3, (int) $pedido->cuotas_cobradas);
        $this->assertSame('credit_card', $pedido->medio_de_pago_cobrado);
        $this->assertSame($this->metodo_tarjeta->id, (int) $pedido->payment_method_id);
    }

    /**
     * Fixture legacy: installments SIN tipo y sin etiqueta del Brick sigue autorizando (no se debilita lo existente).
     */
    public function test_installments_sin_tipo_y_sin_etiqueta_sigue_autorizando()
    {
        $cart = $this->carritoDeTarjeta(true);

        $this->falsearMercadoPago([
            'pagos'        => [$this->respuestaDeMp($this->pagoDeMp($cart), 201)],
            'installments' => $this->installmentsDeTipo(null),
        ]);

        $this->pagarConTarjeta($cart)->assertStatus(201);

        $this->assertCount(1, $this->cobrosAMp());
    }

    /**
     * La etiqueta se ignora fuera del cliente unificado: con varias filas de tarjeta el cobro legacy no cambia.
     */
    public function test_con_varias_filas_la_etiqueta_no_se_exige_y_queda_legacy()
    {
        $this->metodoDeTarjeta($this->comercio, $this->metodo_cc_id);

        $cart = $this->carritoDeTarjeta(true);
        $this->aprobarElPago($cart);

        $this->pagarConTarjeta($cart, ['tarjeta' => ['payment_type_id' => 'debit_card']])->assertStatus(201);

        $this->assertCount(1, $this->cobrosAMp());
    }

    /*
    |---------------------------------------------------------------------------------------------
    | Persistencia del tipo cobrado (pedido de punta a punta, sin plata real)
    |---------------------------------------------------------------------------------------------
    */

    /**
     * Debito en 1 pago: se cobra, el pedido nace y guarda `debit_card`; no hay cuotas ni recargo.
     */
    public function test_debito_en_un_pago_crea_el_pedido_y_persiste_debit_card()
    {
        $cart = $this->carritoDeTarjeta(true);
        $this->aprobarElPago($cart, [
            'installments'       => 1,
            'payment_type_id'    => 'debit_card',
            'payment_method_id'  => 'debvisa',
            'transaction_amount' => 115000,
        ]);

        $respuesta = $this->pagarConTarjeta($cart, [
            'cuotas'         => 1,
            'monto_esperado' => 115000,
            'tarjeta'        => ['payment_type_id' => 'debit_card', 'payment_method_id' => 'debvisa'],
        ])->assertStatus(201);

        $cobros = $this->cobrosAMp();
        $this->assertCount(1, $cobros);
        $this->assertEqualsWithDelta(115000.0, (float) $cobros[0]['body']['transaction_amount'], 0.001);
        $this->assertEquals(1, $cobros[0]['body']['installments']);

        $pedido = Order::findOrFail((int) $respuesta->json('order_id'));

        $this->assertSame('debit_card', $pedido->medio_de_pago_cobrado);
        $this->assertSame(1, (int) $pedido->cuotas_cobradas);
        $this->assertSame($this->metodo_tarjeta->id, (int) $pedido->payment_method_id);
        $this->assertSame($this->claveEsperada($cart->id, 'tok_1'), $this->claveDeIdempotencia($cobros[0]));
        $this->assertSame(1, $this->pedidosDelComercio());
    }

    /**
     * Credito en 1 pago: el pedido guarda `credit_card` (el mismo metodo y la misma fila que el debito).
     */
    public function test_credito_en_un_pago_persiste_credit_card()
    {
        $cart = $this->carritoDeTarjeta(true);
        $this->aprobarElPago($cart, ['installments' => 1, 'transaction_amount' => 115000]);

        $respuesta = $this->pagarConTarjeta($cart, [
            'cuotas'         => 1,
            'monto_esperado' => 115000,
            'tarjeta'        => ['payment_type_id' => 'credit_card'],
        ])->assertStatus(201);

        $pedido = Order::findOrFail((int) $respuesta->json('order_id'));

        $this->assertSame('credit_card', $pedido->medio_de_pago_cobrado);
        $this->assertSame($this->metodo_tarjeta->id, (int) $pedido->payment_method_id);
    }
}
