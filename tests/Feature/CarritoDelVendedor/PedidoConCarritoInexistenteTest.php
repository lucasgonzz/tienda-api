<?php

namespace Tests\Feature\CarritoDelVendedor;

use App\Buyer;
use App\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\CombosYRangos\ArmaComercioConCombosYRangos;
use Tests\TestCase;

/**
 * Mision soporte-t179-m56, CA6 (tienda-api): un pedido sobre un carrito que ya no existe (por
 * ejemplo uno reemplazado desde otra pestana) tiene que decirlo con un 422 y un mensaje claro, no
 * con un 200 vacio que el SPA toma como "pedido enviado".
 */
class PedidoConCarritoInexistenteTest extends TestCase
{
    use ArmaComercioConCombosYRangos, DatabaseTransactions;

    /** Mensaje que ve el comprador. */
    const MENSAJE = 'No encontramos tu carrito. Revisalo y volvé a enviar el pedido.';

    /** @var \App\User */
    private $comercio;

    /** @var \App\Buyer */
    private $vendedor;

    /**
     * Comercio con tienda y vendedor.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->olvidarLasMemorias();
        $this->comercio = $this->comercioConTienda();
        $this->vendedor = Buyer::create([
            'name'      => 'Vendedor Inexistente Test',
            'email'     => 'inexistente-'.uniqid().'@example.com',
            'user_id'   => $this->comercio->id,
            'seller_id' => 1,
        ]);
    }

    /**
     * Limpia las memorias estaticas.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->olvidarLasMemorias();
        parent::tearDown();
    }

    /**
     * `cart_id` que nunca existio: 422 `codigo: carrito` con el mensaje, y ningun pedido nuevo.
     *
     * @return void
     */
    public function test_pedido_con_carrito_inexistente_es_422_con_mensaje()
    {
        $respuesta = $this->actingAs($this->vendedor, 'buyer')->postJson('/api/orders', [
            'cart_id'     => 999999999,
            'commerce_id' => $this->comercio->id,
            'address'     => 'San Martin 100',
        ]);

        $respuesta->assertStatus(422)
            ->assertJsonPath('codigo', 'carrito')
            ->assertJsonPath('message', self::MENSAJE);

        $this->assertSame(0, Order::where('user_id', $this->comercio->id)->count(), 'no se crea ningun pedido');
    }

    /**
     * El caso real: el carrito A fue reemplazado por B (ya no existe) y una pestana vieja manda el
     * pedido con el id de A. Mismo 422 y ningun pedido.
     *
     * @return void
     */
    public function test_pedido_con_el_carrito_ya_reemplazado_es_422_con_mensaje()
    {
        $articulo = $this->articuloPublicado($this->comercio);
        $cuerpo = function ($reemplaza = null) use ($articulo) {
            $datos = [
                'commerce_id' => $this->comercio->id,
                'cart'        => ['articles' => [$this->lineaDelPayload($articulo, 2)], 'promociones_vinoteca' => []],
            ];
            if (!is_null($reemplaza)) {
                $datos['reemplaza_cart_id'] = $reemplaza;
            }
            return $datos;
        };

        $a = $this->actingAs($this->vendedor, 'buyer')->postJson('/api/carts', $cuerpo())->assertStatus(201)->json('cart.id');
        $this->actingAs($this->vendedor, 'buyer')->postJson('/api/carts', $cuerpo($a))->assertStatus(201);

        $respuesta = $this->actingAs($this->vendedor, 'buyer')->postJson('/api/orders', [
            'cart_id'     => $a,
            'commerce_id' => $this->comercio->id,
            'address'     => 'San Martin 100',
        ]);

        $respuesta->assertStatus(422)
            ->assertJsonPath('codigo', 'carrito')
            ->assertJsonPath('message', self::MENSAJE);

        $this->assertSame(0, Order::where('user_id', $this->comercio->id)->count(), 'no se crea ningun pedido');
    }
}
