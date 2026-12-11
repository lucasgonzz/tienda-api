<?php

namespace Tests\Feature\AjustesDeCliente;

use App\Http\Controllers\Helpers\AjustesDeClienteHelper;
use App\Http\Controllers\Helpers\OnlinePaymentHelper;
use App\Cart;
use App\PaymentMethod;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * El pedido que sale de un carrito con descuentos y recargos del cliente (mision
 * descuentos-recargos-por-cliente, 23/9/2026). Le pega a `POST /api/orders` de verdad.
 *
 * 🔴 La invariante: los pivots `discount_order` / `order_surchage` de un pedido son EXACTAMENTE
 * los ajustes con los que se pricearon sus renglones, con el porcentaje de ese momento (la foto).
 * Con eso el ERP arma la venta dividiendo cada renglon por el factor y colgando los mismos
 * ajustes, y el total da lo mismo.
 *
 * ⚠️ Sin DatabaseTransactions: el trait crea tablas (DDL, commit implicito). Se limpia a mano.
 */
class PedidoConAjustesTest extends TestCase
{
    use ArmaAjustesDeCliente;

    protected function setUp(): void
    {
        parent::setUp();

        $this->armarAjustes();

        /* `orders.order_status_id` es NOT NULL y store() lo busca por nombre. */
        if (!DB::table('order_statuses')->where('name', 'Sin confirmar')->exists()) {
            $this->anotar('order_statuses', DB::table('order_statuses')->insertGetId([
                'name'       => 'Sin confirmar',
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]));
        }
    }

    protected function tearDown(): void
    {
        $this->limpiarAjustes();

        parent::tearDown();
    }

    /** El caso del plan: pedido con 10% + 5%, renglon al precio ajustado y los dos pivots. */
    public function test_el_pedido_guarda_los_ajustes_con_su_porcentaje()
    {
        $comprador = $this->compradorVinculado();
        $descuento = $this->crearDescuento(10);
        $recargo = $this->crearRecargo(5);
        $this->vincular($comprador, [$descuento], [$recargo]);
        $articulo = $this->crearArticulo(1000);
        $this->actingAs($comprador, 'buyer');

        $cart_id = $this->guardarCarrito([$this->lineaDelSpa($articulo, 2)]);
        $total_original = (float) DB::table('carts')->where('id', $cart_id)->value('total');

        $order_id = $this->crearPedido($cart_id);

        $this->assertSame(
            $this->conRecargoOnline(945.0),
            (float) DB::table('article_order')->where('order_id', $order_id)->value('price'),
            'el renglon del pedido es el precio de la linea del carrito (+ el recargo online de siempre)'
        );
        $this->assertSame(1890.0, (float) DB::table('orders')->where('id', $order_id)->value('total'));
        $this->assertSame($total_original, (float) DB::table('orders')->where('id', $order_id)->value('total'));

        $descuentos = DB::table(AjustesDeClienteHelper::TABLA_DESCUENTOS_DEL_PEDIDO)->where('order_id', $order_id)->get();
        $recargos = DB::table(AjustesDeClienteHelper::TABLA_RECARGOS_DEL_PEDIDO)->where('order_id', $order_id)->get();

        $this->assertCount(1, $descuentos);
        $this->assertSame($descuento, (int) $descuentos[0]->discount_id);
        $this->assertSame(10.0, (float) $descuentos[0]->percentage);

        $this->assertCount(1, $recargos);
        $this->assertSame($recargo, (int) $recargos[0]->surchage_id);
        $this->assertSame(5.0, (float) $recargos[0]->percentage);
    }

    /** La extensión apagada excluye los ajustes del catálogo, el carrito y el pedido. */
    public function test_sin_extension_no_se_aplican_ajustes_en_un_pedido_nuevo()
    {
        $comprador = $this->compradorVinculado();
        $this->vincular($comprador, [$this->crearDescuento(10)], [$this->crearRecargo(5)]);
        $articulo = $this->crearArticulo(1000);
        $this->actingAs($comprador, 'buyer');
        $this->desactivarExtensionDeAjustes();

        $linea = $this->lineaDelSpa($articulo, 2);
        $cart_id = $this->guardarCarrito([$linea]);
        $order_id = $this->crearPedido($cart_id);

        $this->assertSame(1000.0, (float) $linea['final_price']);
        $this->assertArrayNotHasKey('ajustes_de_cliente', $linea);
        $this->assertSame(2000.0, (float) DB::table('orders')->where('id', $order_id)->value('total'));
        $this->assertSame(0, DB::table(AjustesDeClienteHelper::TABLA_DESCUENTOS_DEL_PEDIDO)->where('order_id', $order_id)->count());
        $this->assertSame(0, DB::table(AjustesDeClienteHelper::TABLA_RECARGOS_DEL_PEDIDO)->where('order_id', $order_id)->count());
    }

    /** Un error al guardar el segundo ajuste revierte también el pedido y el primer ajuste. */
    public function test_el_pedido_y_sus_ajustes_se_guardan_juntos()
    {
        $comprador = $this->compradorVinculado();
        $descuento = $this->crearDescuento(10);
        $this->vincular($comprador, [$descuento], [$this->crearRecargo(5)]);
        $articulo = $this->crearArticulo(1000);
        $this->actingAs($comprador, 'buyer');
        $cart_id = $this->guardarCarrito([$this->lineaDelSpa($articulo)]);
        $this->olvidarMemorias();

        DB::unprepared("CREATE TRIGGER prueba_ajustes_pedido BEFORE INSERT ON order_surchage
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Falla simulada al guardar el recargo'");

        try {
            $respuesta = $this->postJson('/api/orders', [
                'cart_id' => $cart_id,
                'commerce_id' => $this->comercio->id,
                'address' => 'San Martin 100',
            ]);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS prueba_ajustes_pedido');
            // Si el código falla la prueba, el tearDown igualmente limpia el pedido parcial.
            $order_id = DB::table('orders')->where('buyer_id', $comprador->id)->value('id');
            if ($order_id) {
                $this->anotar('orders', $order_id);
            }
        }

        $respuesta->assertStatus(500);
        $this->assertNull($order_id);
        $this->assertDatabaseHas('carts', ['id' => $cart_id, 'total' => 945]);
        $this->assertDatabaseMissing('discount_order', ['discount_id' => $descuento]);
    }

    /** Un POST directo debe quitar el recargo incluso si no hubo un PUT intermedio. */
    public function test_el_pedido_recalcula_si_desaparecen_todos_los_ajustes()
    {
        if (!Schema::hasColumn('carts', 'ajustes_de_cliente_aplicados')) {
            Schema::table('carts', function (Blueprint $table) {
                $table->boolean('ajustes_de_cliente_aplicados')->default(false);
            });
        }

        $comprador = $this->compradorVinculado();
        $this->vincular($comprador, [], [$this->crearRecargo(15)]);
        $articulo = $this->crearArticulo(1000);
        $this->actingAs($comprador, 'buyer');
        $cart_id = $this->guardarCarrito([$this->lineaDelSpa($articulo)]);
        $this->assertDatabaseHas('carts', ['id' => $cart_id, 'total' => 1150, 'ajustes_de_cliente_aplicados' => 1]);

        $this->desactivarExtensionDeAjustes();
        $order_id = $this->crearPedido($cart_id);

        $this->assertSame(1000.0, (float) DB::table('orders')->where('id', $order_id)->value('total'));
        $this->assertDatabaseMissing('order_surchage', ['order_id' => $order_id]);
    }

    /** Cada renglón y el subtotal de productos conservan el importe web que acepta el comprador. */
    public function test_recargo_web_y_ajustes_conservan_el_importe_mostrado_y_cobrado()
    {
        $configuracion = $this->comercio->online_configuration;
        $original = $configuracion->online_price_surchage;
        $configuracion->online_price_surchage = 7.5;
        $configuracion->save();

        try {
            $comprador = $this->compradorVinculado();
            $this->vincular($comprador, [$this->crearDescuento(10)]);
            $articulo = $this->crearArticulo(100.05);
            $this->actingAs($comprador, 'buyer');

            $cart_id = $this->guardarCarrito([$this->lineaDelSpa($articulo, 3)]);
            $cart = Cart::findOrFail($cart_id);
            $pago = OnlinePaymentHelper::items_del_carrito($cart, $this->comercio, new PaymentMethod());
            $order_id = $this->crearPedido($cart_id);

            $this->assertSame(96.8, (float) $pago[0]['final_price']);
            $this->assertSame(96.8, (float) DB::table('article_order')->where('order_id', $order_id)->value('price'));
            $this->assertSame(290.4, (float) DB::table('orders')->where('id', $order_id)->value('total'));
        } finally {
            $configuracion->online_price_surchage = $original;
            $configuracion->save();
        }
    }

    /** El comprador vuelve a revisar el importe cuando cambian sus condiciones durante el checkout. */
    public function test_si_el_subtotal_personalizado_cambia_el_pedido_requiere_confirmacion_nueva()
    {
        $comprador = $this->compradorVinculado();
        $descuento = $this->crearDescuento(10);
        $this->vincular($comprador, [$descuento]);
        $articulo = $this->crearArticulo(1000);
        $this->actingAs($comprador, 'buyer');

        $cart_id = $this->guardarCarrito([$this->lineaDelSpa($articulo)]);
        DB::table('discounts')->where('id', $descuento)->update(['percentage' => 5]);
        $this->olvidarMemorias();

        $respuesta = $this->postJson('/api/orders', [
            'cart_id' => $cart_id,
            'commerce_id' => $this->comercio->id,
            'subtotal_ajustado_esperado' => 900,
        ]);

        $order_id = DB::table('orders')->where('buyer_id', $comprador->id)->value('id');
        if ($order_id) {
            $this->anotar('orders', $order_id);
        }

        $respuesta->assertStatus(409)->assertJsonPath('codigo', 'subtotal_ajustado_cambio');
        $this->assertSame(950.0, (float) $respuesta->json('cart.total'));
        $this->assertNull($order_id);

        $this->crearPedido($cart_id);
    }

    /** Una preferencia con importe viejo se cierra antes de pedir credenciales o llamar al SDK. */
    public function test_checkout_pro_rechaza_el_importe_personalizado_viejo_antes_de_emitir_preferencia()
    {
        $comprador = $this->compradorVinculado();
        $descuento = $this->crearDescuento(10);
        $this->vincular($comprador, [$descuento]);
        $articulo = $this->crearArticulo(1000);
        $this->actingAs($comprador, 'buyer');

        $cart_id = $this->guardarCarrito([$this->lineaDelSpa($articulo)]);
        DB::table('discounts')->where('id', $descuento)->update(['percentage' => 5]);
        $this->olvidarMemorias();

        $metodo_id = DB::table('payment_methods')->insertGetId([
            'name' => 'Medio de prueba sin credenciales',
            'user_id' => $this->comercio->id,
        ]);
        try {
            $respuesta = $this->postJson('/api/mercado-pago/preference', [
                'cart_id' => $cart_id,
                'subtotal_ajustado_esperado' => 900,
                'payment_method' => ['id' => $metodo_id, 'user_id' => $this->comercio->id],
            ]);
        } finally {
            DB::table('payment_methods')->where('id', $metodo_id)->delete();
        }

        $respuesta->assertStatus(409)->assertJsonPath('codigo', 'subtotal_ajustado_cambio');
        $this->assertSame(950.0, (float) $respuesta->json('cart.precio_web_ajustado.subtotal'));
    }

    /**
     * 🔴 El comerciante cambia el recargo DESPUES del ultimo guardado del carrito y ANTES del
     * pedido. El pedido tiene que salir coherente: renglones re-priceados con el 10% y el pivot con
     * el 10%, no el renglon del 5% con un pivot que dice 10%.
     */
    public function test_si_los_ajustes_cambiaron_el_pedido_sale_coherente()
    {
        $comprador = $this->compradorVinculado();
        $recargo = $this->crearRecargo(5);
        $this->vincular($comprador, [$this->crearDescuento(10)], [$recargo]);
        $articulo = $this->crearArticulo(1000);
        $this->actingAs($comprador, 'buyer');

        $cart_id = $this->guardarCarrito([$this->lineaDelSpa($articulo)]);

        DB::table('surchages')->where('id', $recargo)->update(['percentage' => 10]);
        $this->olvidarMemorias();

        $order_id = $this->crearPedido($cart_id);

        /* 1000 × 0,9 × 1,1 = 990 */
        $this->assertSame($this->conRecargoOnline(990.0), (float) DB::table('article_order')->where('order_id', $order_id)->value('price'));
        $this->assertSame(990.0, (float) DB::table('orders')->where('id', $order_id)->value('total'));
        $this->assertSame(10.0, (float) DB::table(AjustesDeClienteHelper::TABLA_RECARGOS_DEL_PEDIDO)->where('order_id', $order_id)->value('percentage'));
    }

    /** Un pedido sin ajustes no escribe pivots: para el ERP es el pedido de siempre. */
    public function test_un_pedido_sin_ajustes_no_escribe_pivots()
    {
        $comprador = $this->compradorVinculado();
        $articulo = $this->crearArticulo(1000);
        $this->actingAs($comprador, 'buyer');

        $cart_id = $this->guardarCarrito([$this->lineaDelSpa($articulo)]);

        $order_id = $this->crearPedido($cart_id);

        $this->assertSame(0, DB::table(AjustesDeClienteHelper::TABLA_DESCUENTOS_DEL_PEDIDO)->where('order_id', $order_id)->count());
        $this->assertSame(0, DB::table(AjustesDeClienteHelper::TABLA_RECARGOS_DEL_PEDIDO)->where('order_id', $order_id)->count());
        $this->assertSame($this->conRecargoOnline(1000.0), (float) DB::table('article_order')->where('order_id', $order_id)->value('price'));
    }

    /**
     * 🔴 Tablas de lectura presentes pero SIN las del pedido (esquema a medio llegar): el pedido se
     * crea igual, sin pivots, y el comprador recibe su 201.
     */
    public function test_sin_las_tablas_del_pedido_el_pedido_se_crea_igual()
    {
        $comprador = $this->compradorVinculado();
        $this->vincular($comprador, [$this->crearDescuento(10)]);
        $articulo = $this->crearArticulo(1000);
        $this->actingAs($comprador, 'buyer');

        $cart_id = $this->guardarCarrito([$this->lineaDelSpa($articulo)]);

        $this->esconderTabla(AjustesDeClienteHelper::TABLA_DESCUENTOS_DEL_PEDIDO);

        $order_id = $this->crearPedido($cart_id);

        $this->restaurarTablas();

        $this->assertSame($this->conRecargoOnline(900.0), (float) DB::table('article_order')->where('order_id', $order_id)->value('price'));
        $this->assertSame(0, DB::table(AjustesDeClienteHelper::TABLA_DESCUENTOS_DEL_PEDIDO)->where('order_id', $order_id)->count());
    }

    /**
     * 🔴 El ERP le saca el cliente al comprador con el carrito armado. El SPA guarda el carrito
     * (PUT) con los articulos que tenia en pantalla, ajustados (945, base 1000): la linea vuelve a
     * 1000 y el pedido nace sin pivots. Es coherente: sin ajustes, sin descuento.
     */
    public function test_si_el_erp_le_saca_el_cliente_la_linea_vuelve_a_la_base_y_el_pedido_nace_sin_pivots()
    {
        $comprador = $this->compradorVinculado();
        $this->vincular($comprador, [$this->crearDescuento(10)], [$this->crearRecargo(5)]);
        $articulo = $this->crearArticulo(1000);
        $this->actingAs($comprador, 'buyer');

        $linea = $this->lineaDelSpa($articulo);
        $cart_id = $this->guardarCarrito([$linea]);
        $this->assertSame(945.0, (float) DB::table('article_cart')->where('cart_id', $cart_id)->value('price'));

        DB::table('buyers')->where('id', $comprador->id)->update(['comercio_city_client_id' => null]);
        $comprador->comercio_city_client_id = null;
        $this->olvidarMemorias();

        $this->putJson('/api/carts', [
            'id'                   => $cart_id,
            'articles'             => [$linea],
            'promociones_vinoteca' => [],
            'combos'               => [],
        ])->assertStatus(200);

        $this->assertSame(1000.0, (float) DB::table('article_cart')->where('cart_id', $cart_id)->value('price'));

        $order_id = $this->crearPedido($cart_id);

        $this->assertSame($this->conRecargoOnline(1000.0), (float) DB::table('article_order')->where('order_id', $order_id)->value('price'));
        $this->assertSame(0, DB::table(AjustesDeClienteHelper::TABLA_DESCUENTOS_DEL_PEDIDO)->where('order_id', $order_id)->count());
        $this->assertSame(0, DB::table(AjustesDeClienteHelper::TABLA_RECARGOS_DEL_PEDIDO)->where('order_id', $order_id)->count());
    }

    /**
     * 🔴 Un invitado compra con el email de una ficha SIN credencial que esta vinculada a un
     * cliente con ajustes. `POST /api/buyer` le abre sesion en el guard a esa ficha, pero eso es
     * la identidad del checkout y no la cuenta del cliente: ni el precio que ve, ni la linea, ni el
     * pedido llevan los ajustes. Sin esta guarda, cualquiera que supiera el email se llevaba el
     * descuento (o pagaba un recargo que no vio).
     */
    public function test_el_checkout_de_invitado_con_el_email_de_una_ficha_vinculada_no_aplica_ajustes()
    {
        $ficha = $this->fichaDeInvitadoVinculada();
        $this->vincular($ficha, [$this->crearDescuento(10)], [$this->crearRecargo(5)]);
        $articulo = $this->crearArticulo(1000);

        $this->postJson('/api/buyer', [
            'name'        => 'Invitado',
            'email'       => $ficha->email,
            'commerce_id' => $this->comercio->id,
        ])->assertSuccessful();

        /* Precondicion: la ficha quedo en el guard, que es justamente lo peligroso. */
        $this->assertSame((int) $ficha->id, (int) $this->app['auth']->guard('buyer')->id());

        $linea = $this->lineaDelSpa($articulo);
        $this->assertSame(1000.0, (float) $linea['final_price'], 'el invitado ve el precio de lista');

        $cart_id = $this->guardarCarrito([$linea]);
        $this->assertSame(1000.0, (float) DB::table('article_cart')->where('cart_id', $cart_id)->value('price'));

        $order_id = $this->crearPedido($cart_id);

        $this->assertSame($this->conRecargoOnline(1000.0), (float) DB::table('article_order')->where('order_id', $order_id)->value('price'));
        $this->assertSame(0, DB::table(AjustesDeClienteHelper::TABLA_DESCUENTOS_DEL_PEDIDO)->where('order_id', $order_id)->count());
        $this->assertSame(0, DB::table(AjustesDeClienteHelper::TABLA_RECARGOS_DEL_PEDIDO)->where('order_id', $order_id)->count());
    }

    /**
     * POST /api/carts, como el SPA. Devuelve el id del carrito.
     *
     * @param array $articulos
     * @return int
     */
    private function guardarCarrito(array $articulos)
    {
        $this->olvidarMemorias();

        $respuesta = $this->postJson('/api/carts', [
            'commerce_id' => $this->comercio->id,
            'cart'        => [
                'articles'             => $articulos,
                'promociones_vinoteca' => [],
                'combos'               => [],
            ],
        ]);

        $respuesta->assertStatus(201);

        $cart_id = (int) $respuesta->json('cart.id');
        $this->anotarCarrito($cart_id);

        return $cart_id;
    }

    /**
     * POST /api/orders. Devuelve el id del pedido.
     *
     * @param int $cart_id
     * @return int
     */
    private function crearPedido($cart_id)
    {
        $this->olvidarMemorias();

        $respuesta = $this->postJson('/api/orders', [
            'cart_id'     => $cart_id,
            'commerce_id' => $this->comercio->id,
            'address'     => 'San Martin 100',
        ]);

        $respuesta->assertStatus(201);

        $order_id = (int) $respuesta->json('order_id');
        $this->anotar('orders', $order_id);

        return $order_id;
    }

    /**
     * El renglon del pedido lleva encima el recargo online de la configuracion del comercio, como
     * siempre (OrderHelper::attachArticles). Se replica aca para que el caso no dependa de como
     * este sembrado el comercio del slot.
     *
     * @param float $precio
     * @return float
     */
    private function conRecargoOnline($precio)
    {
        $recargo_online = $this->comercio->online_configuration->online_price_surchage;

        if (!is_null($recargo_online)) {
            $precio += $precio * (float) $recargo_online / 100;
        }

        return round($precio, 2);
    }
}
