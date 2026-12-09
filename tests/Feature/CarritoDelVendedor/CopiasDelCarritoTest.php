<?php

namespace Tests\Feature\CarritoDelVendedor;

use App\Article;
use App\Buyer;
use App\Cart;
use App\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\CombosYRangos\ArmaComercioConCombosYRangos;
use Tests\TestCase;

/**
 * Mision soporte-t179-m56 (ticket #179, Golonorte): el vendedor cierra y reabre la tienda y
 * reaparecen los productos que ya habia enviado como pedido. CA1 a CA5 y CA7 de tienda-api.
 *
 * Causa medida: cuando el vendedor elige el cliente en el pago, tienda-spa reinicia el checkout
 * conservando las lineas pero soltando el `id` del carrito. El siguiente guardado hace POST y crea
 * un carrito B identico; el carrito A (mismas lineas, sin pedido) queda abierto y `lastCart` lo
 * devuelve al reabrir. El SPA ahora avisa cual era el carrito anterior con el campo opcional
 * `reemplaza_cart_id`, y el servidor lo descarta solo si es del mismo comprador y comercio, no se
 * envio y no tiene un pago. NUNCA se limpia por coincidencia de productos (CA4).
 */
class CopiasDelCarritoTest extends TestCase
{
    use ArmaComercioConCombosYRangos, DatabaseTransactions;

    /** Ruta del endpoint que guarda el carrito. */
    const RUTA_CARRITOS = '/api/carts';

    /** @var \App\User Comercio propio de cada test. */
    private $comercio;

    /** @var \App\Buyer El vendedor (tiene `seller_id`) logueado en el guard `buyer`. */
    private $vendedor;

    /** @var \App\Article Articulo con variante que arma las lineas. */
    private $articulo_x;

    /** @var \App\Article Articulo sin variante. */
    private $articulo_y;

    /** @var int Variante V1 del articulo X. */
    private $variante_v1;

    /**
     * Comercio con tienda, vendedor, y dos articulos (uno con variante).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->olvidarLasMemorias();

        $this->comercio = $this->comercioConTienda();
        $this->vendedor = $this->comprador_del_comercio($this->comercio, ['seller_id' => 1]);

        $this->articulo_x = $this->articuloPublicado($this->comercio, ['stock' => 100]);
        $this->articulo_y = $this->articuloPublicado($this->comercio, ['stock' => 100]);
        $this->variante_v1 = DB::table('article_variants')->insertGetId([
            'article_id' => $this->articulo_x->id,
            'stock'      => 50,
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

    // ───────────────────────── CA1: la causa ─────────────────────────

    /**
     * El carrito A se reemplaza por B: A desaparece (con sus lineas), B se envia como pedido y al
     * reabrir la tienda no queda nada abierto. Hoy A sigue y `last-cart` lo devuelve.
     *
     * @return void
     */
    public function test_el_carrito_reemplazado_por_el_vendedor_no_reaparece()
    {
        $cliente = $this->comprador_del_comercio($this->comercio);

        $a = $this->guardar_carrito();
        $b = $this->guardar_carrito($a);

        $this->assertNotSame($a, $b, 'el POST con reemplazo crea un carrito nuevo');
        $this->assertDatabaseMissing('carts', ['id' => $a]);
        $this->assertDatabaseMissing('article_cart', ['cart_id' => $a]);
        $this->assertDatabaseHas('carts', ['id' => $b]);

        $this->enviar_pedido($b, $cliente)->assertStatus(201);

        $pedido = Order::where('user_id', $this->comercio->id)->orderBy('id', 'DESC')->first();
        $this->assertNotNull($pedido);
        $this->assertSame((int) $pedido->id, (int) Cart::find($b)->order_id, 'B queda vinculado al pedido');

        $this->ultimo_carrito()->assertOk()->assertJsonPath('has_last_cart', false);
    }

    // ───────────────────────── CA2: dos pedidos consecutivos ─────────────────────────

    /**
     * El flujo del ticket: dos pedidos seguidos del vendedor, a dos clientes distintos, en la misma
     * sesion. No tiene que quedar ningun carrito abierto despues de cada pedido.
     *
     * @return void
     */
    public function test_dos_pedidos_consecutivos_del_vendedor_no_dejan_copias()
    {
        $clientes = [
            $this->comprador_del_comercio($this->comercio),
            $this->comprador_del_comercio($this->comercio),
        ];
        $carritos_enviados = [];

        foreach ($clientes as $cliente) {
            $a = $this->guardar_carrito();
            $b = $this->guardar_carrito($a);

            $this->enviar_pedido($b, $cliente)->assertStatus(201);
            $carritos_enviados[] = $b;

            $this->ultimo_carrito()->assertOk()->assertJsonPath('has_last_cart', false);
        }

        $pedidos = Order::where('user_id', $this->comercio->id)->orderBy('id')->get();
        $this->assertCount(2, $pedidos, 'un pedido por cliente');
        $this->assertSame(
            [(int) $clientes[0]->id, (int) $clientes[1]->id],
            $pedidos->pluck('buyer_id')->map(function ($id) { return (int) $id; })->all()
        );

        $this->assertSame(2, Cart::where('buyer_id', $this->vendedor->id)->whereNotNull('order_id')->count(), 'dos carritos vinculados');
        $this->assertSame(0, Cart::where('buyer_id', $this->vendedor->id)->whereNull('order_id')->count(), 'ningun carrito abierto del vendedor');
    }

    // ───────────────────────── CA3: lo legitimo no se borra ─────────────────────────

    /**
     * Casos en los que `reemplaza_cart_id` apunta a un carrito que NO se puede reemplazar: se crea
     * el nuevo igual (201) y el apuntado queda intacto (mismas lineas y total).
     *
     * @dataProvider casos_que_no_se_pueden_reemplazar
     * @param  string  $caso  a: de otro comprador, b: con pedido, c: con pago, d: con preferencia emitida, e: de otro comercio.
     * @return void
     */
    public function test_no_borra_carritos_que_no_puede_reemplazar($caso)
    {
        $objetivo = $this->guardar_carrito();

        switch ($caso) {
            case 'a':
                // Un carrito de OTRO comprador que esta sesion nunca creo (no esta en `carritos_propios`):
                // se arma aparte, copiando las lineas del que acaba de guardar el vendedor.
                $ajeno = Cart::create([
                    'buyer_id' => $this->comprador_del_comercio($this->comercio)->id,
                    'user_id'  => $this->comercio->id,
                    'total'    => 0,
                ]);
                foreach (DB::table('article_cart')->where('cart_id', $objetivo)->get() as $linea) {
                    $datos = (array) $linea;
                    unset($datos['id']);
                    $datos['cart_id'] = $ajeno->id;
                    DB::table('article_cart')->insert($datos);
                }
                $objetivo = $ajeno->id;
                break;
            case 'b':
                DB::table('carts')->where('id', $objetivo)->update(['order_id' => 987654]);
                break;
            case 'c':
                DB::table('carts')->where('id', $objetivo)->update(['payment_id' => 4455]);
                break;
            case 'd':
                if (!Schema::hasColumn('carts', 'preferencia_online_emitida')) {
                    $this->markTestSkipped('La base no tiene carts.preferencia_online_emitida: el caso no existe en este esquema.');
                }
                DB::table('carts')->where('id', $objetivo)->update(['preferencia_online_emitida' => 1]);
                break;
            case 'e':
                DB::table('carts')->where('id', $objetivo)->update(['user_id' => $this->comercioConTienda()->id]);
                break;
        }

        $antes = $this->foto_del_carrito($objetivo);
        $total_de_carritos = Cart::count();

        $nuevo = $this->guardar_carrito($objetivo);

        $this->assertNotSame($objetivo, $nuevo);
        $this->assertSame($total_de_carritos + 1, Cart::count(), 'el carrito nuevo se crea y no se borra nada');
        $this->assertSame($antes, $this->foto_del_carrito($objetivo), 'el carrito apuntado queda intacto');
    }

    /**
     * Los casos del dataProvider de CA3.
     *
     * @return array
     */
    public static function casos_que_no_se_pueden_reemplazar()
    {
        return [
            'a. de otro comprador' => ['a'],
            'b. ya enviado (order_id)' => ['b'],
            'c. con pago (payment_id)' => ['c'],
            'd. preferencia de pago emitida' => ['d'],
            'e. de otro comercio' => ['e'],
        ];
    }

    // ───────────────────────── CA4: no se limpia por coincidencia de productos ─────────────────────────

    /**
     * El vendedor tiene un carrito C legitimo con EXACTAMENTE las mismas lineas que A y B. Solo se
     * descarta el que el SPA nombra (A): C sigue y `last-cart` lo devuelve.
     *
     * @return void
     */
    public function test_no_limpia_por_coincidencia_de_productos()
    {
        $cliente = $this->comprador_del_comercio($this->comercio);

        $a = $this->guardar_carrito();
        $c = $this->guardar_carrito();
        $b = $this->guardar_carrito($a);

        $this->assertDatabaseMissing('carts', ['id' => $a]);

        $this->enviar_pedido($b, $cliente)->assertStatus(201);

        $this->assertDatabaseHas('carts', ['id' => $c]);
        $this->assertDatabaseHas('article_cart', ['cart_id' => $c, 'article_id' => $this->articulo_x->id, 'variant_id' => $this->variante_v1]);
        $this->ultimo_carrito()->assertOk()
            ->assertJsonPath('has_last_cart', true)
            ->assertJsonPath('last_cart.id', $c);
    }

    /**
     * Sin `reemplaza_cart_id` el POST no borra nada: un carrito mas, como siempre.
     *
     * @return void
     */
    public function test_sin_campo_no_borra_nada()
    {
        $a = $this->guardar_carrito();
        $total_de_carritos = Cart::count();

        $b = $this->guardar_carrito();

        $this->assertSame($total_de_carritos + 1, Cart::count());
        $this->assertDatabaseHas('carts', ['id' => $a]);
        $this->assertDatabaseHas('carts', ['id' => $b]);
    }

    // ───────────────────────── CA5: nunca Server Error con el campo ─────────────────────────

    /**
     * Valores raros en `reemplaza_cart_id`: siempre 201 y ningun carrito borrado.
     *
     * @dataProvider valores_invalidos_de_reemplazo
     * @param  mixed  $valor
     * @return void
     */
    public function test_reemplazo_invalido_nunca_es_error($valor)
    {
        $a = $this->guardar_carrito();
        $total_de_carritos = Cart::count();

        $respuesta = $this->postJson(self::RUTA_CARRITOS, $this->cuerpo_del_carrito($valor));

        $respuesta->assertStatus(201);
        $this->assertSame($total_de_carritos + 1, Cart::count(), 'no se borra nada');
        $this->assertDatabaseHas('carts', ['id' => $a]);
    }

    /**
     * Los valores del dataProvider de CA5.
     *
     * @return array
     */
    public static function valores_invalidos_de_reemplazo()
    {
        return [
            'texto' => ['abc'],
            'id inexistente enorme' => [999999999],
            'arreglo' => [[1]],
            'negativo' => [-3],
            'nulo' => [null],
        ];
    }

    // ───────────────────────── CA7: no duplica pedidos ─────────────────────────

    /**
     * Guardia de regresion: reenviar el pedido del mismo carrito no crea un tercero. El flujo actual
     * reemplaza o devuelve el mismo pedido, pero el total del comercio sigue siendo 2.
     *
     * @return void
     */
    public function test_reenviar_el_mismo_carrito_no_duplica_pedidos()
    {
        $clientes = [
            $this->comprador_del_comercio($this->comercio),
            $this->comprador_del_comercio($this->comercio),
        ];
        $primer_carrito = null;

        foreach ($clientes as $indice => $cliente) {
            $a = $this->guardar_carrito();
            $b = $this->guardar_carrito($a);
            $this->enviar_pedido($b, $cliente)->assertStatus(201);
            if ($indice === 0) {
                $primer_carrito = $b;
            }
        }

        $this->assertSame(2, Order::where('user_id', $this->comercio->id)->count());

        $this->enviar_pedido($primer_carrito, $clientes[0]);

        $this->assertSame(2, Order::where('user_id', $this->comercio->id)->count(), 'reenviar no crea un tercer pedido');
    }

    // ───────────────────────── ayudas ─────────────────────────

    /**
     * Comprador (o vendedor) del comercio, con mail unico.
     *
     * @param  \App\User  $comercio
     * @param  array  $extra  Columnas extra (`seller_id`).
     * @return \App\Buyer
     */
    private function comprador_del_comercio($comercio, array $extra = [])
    {
        return Buyer::create(array_merge([
            'name'    => 'Comprador Copias Test',
            'email'   => 'copias-'.uniqid().'@example.com',
            'user_id' => $comercio->id,
        ], $extra));
    }

    /**
     * Las dos lineas del ticket: articulo X cantidad 3 con variante V1, y articulo Y cantidad 1 sin variante.
     *
     * @return array
     */
    private function lineas_del_ticket()
    {
        return [
            $this->lineaDelPayload($this->articulo_x, 3, [
                'pivot' => ['amount' => 3, 'notes' => null, 'variant_id' => $this->variante_v1],
            ]),
            $this->lineaDelPayload($this->articulo_y, 1),
        ];
    }

    /**
     * Cuerpo de `POST /api/carts` con las lineas del ticket y, si se pasa, `reemplaza_cart_id`.
     *
     * @param  mixed  $reemplaza  Valor del campo; `false` = no mandar la clave.
     * @return array
     */
    private function cuerpo_del_carrito($reemplaza = false)
    {
        $cuerpo = [
            'commerce_id' => $this->comercio->id,
            'cart'        => [
                'articles'             => $this->lineas_del_ticket(),
                'promociones_vinoteca' => [],
            ],
        ];

        if ($reemplaza !== false) {
            $cuerpo['reemplaza_cart_id'] = $reemplaza;
        }

        return $cuerpo;
    }

    /**
     * Guarda el carrito del vendedor por el endpoint real (queda en la sesion) y devuelve su id.
     *
     * @param  int|false  $reemplaza  Id del carrito que este reemplaza; `false` = no mandar el campo.
     * @return int
     */
    private function guardar_carrito($reemplaza = false)
    {
        $respuesta = $this->actingAs($this->vendedor, 'buyer')
            ->postJson(self::RUTA_CARRITOS, $this->cuerpo_del_carrito($reemplaza));

        $respuesta->assertStatus(201);

        return (int) $respuesta->json('cart.id');
    }

    /**
     * El vendedor envia el pedido de un carrito a nombre de un cliente de su comercio.
     *
     * @param  int  $cart_id
     * @param  \App\Buyer  $cliente
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar_pedido($cart_id, Buyer $cliente)
    {
        return $this->actingAs($this->vendedor, 'buyer')->postJson('/api/orders', [
            'cart_id'     => $cart_id,
            'commerce_id' => $this->comercio->id,
            'buyer_id'    => $cliente->id,
            'address'     => 'San Martin 100',
        ]);
    }

    /**
     * Lo que ve el vendedor al reabrir la tienda.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function ultimo_carrito()
    {
        return $this->actingAs($this->vendedor, 'buyer')->getJson('/api/carts/last-cart/'.$this->comercio->id);
    }

    /**
     * Foto comparable de un carrito: sus columnas relevantes y sus lineas.
     *
     * @param  int  $cart_id
     * @return array
     */
    private function foto_del_carrito($cart_id)
    {
        $carrito = DB::table('carts')->where('id', $cart_id)->first();
        $lineas = DB::table('article_cart')->where('cart_id', $cart_id)->orderBy('article_id')
            ->get(['article_id', 'variant_id', 'amount'])
            ->map(function ($linea) { return (array) $linea; })->all();

        return [
            'existe'     => !is_null($carrito),
            'total'      => $carrito ? (string) $carrito->total : null,
            'buyer_id'   => $carrito ? $carrito->buyer_id : null,
            'user_id'    => $carrito ? $carrito->user_id : null,
            'order_id'   => $carrito ? $carrito->order_id : null,
            'payment_id' => $carrito ? $carrito->payment_id : null,
            'lineas'     => $lineas,
        ];
    }
}
