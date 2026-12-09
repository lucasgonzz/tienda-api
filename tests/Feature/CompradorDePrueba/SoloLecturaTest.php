<?php

namespace Tests\Feature\CompradorDePrueba;

use App\Cart;
use App\Order;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * CA4 — El comprador de prueba mira y carga el carrito, pero no genera pedidos, pagos ni mensajes.
 *
 * Todo lo que escribe en el comercio o dispara un efecto real (mail, WhatsApp, cobro, aviso en vivo,
 * consulta paga) se corta con 403 `comprador_de_prueba_solo_lectura` ANTES de llegar al controller,
 * y cada intento queda auditado. Un comprador real del mismo comercio no se ve afectado.
 */
class SoloLecturaTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCompradorDePrueba;

    /** @var array */
    private $a;

    /** @var array */
    private $cred;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararCompradorDePrueba();
        $this->a = $this->armarTienda('A');
        $this->cred = $this->crearCompradorDePrueba($this->a['comercio']);
    }

    protected function tearDown(): void
    {
        $this->limpiarCompradorDePrueba();

        parent::tearDown();
    }

    /**
     * Las rutas de CA4: método y ruta. El id de `favorite` no importa (el corte es previo al controller).
     *
     * @return array
     */
    public static function rutas_de_escritura()
    {
        return [
            'crear pedido'                => ['POST', '/api/orders'],
            'pagar con tarjeta (MP)'      => ['POST', '/api/mercado-pago/tarjeta/pagar'],
            'pago'                        => ['POST', '/api/payments'],
            'datos de tarjeta'            => ['POST', '/api/payment-card-info'],
            'mensaje al comercio'         => ['POST', '/api/messages'],
            'pregunta sobre un artículo'  => ['POST', '/api/questions'],
            'pedido de llamada'           => ['POST', '/api/calls'],
            'avisarme cuando haya stock'  => ['POST', '/api/advises'],
            'mail al comercio'            => ['POST', '/api/mail-to-commerce'],
            'cotizar envío (consulta paga)' => ['POST', '/api/envios/cotizar'],
            'cambiar contraseña'          => ['PUT', '/api/buyer/password'],
            'reenviar código de registro' => ['POST', '/register/resend-code'],
            'favorito (GET que escribe)'  => ['GET', '/api/articles/favorite/1'],
        ];
    }

    /**
     * CA4: cada ruta que escribe o dispara algo responde 403 con su código, sin pedidos, jobs ni mails.
     *
     * @param  string  $metodo
     * @param  string  $ruta
     */
    #[DataProvider('rutas_de_escritura')]
    public function test_no_puede_crear_pedido_ni_pagar($metodo, $ruta)
    {
        $this->iniciarSesion($this->cred['email'], $this->cred['password'], $this->a['comercio']->id)->assertStatus(200);

        Bus::fake();
        Mail::fake();
        Notification::fake();
        $pedidos = Order::where('user_id', $this->a['comercio']->id)->count();
        $bloqueos = $this->eventos('accion_bloqueada', $this->a['comercio']->id)->count();

        $respuesta = $this->pedirConSesion($metodo, $ruta, [
            'commerce_id' => $this->a['comercio']->id,
            'cart_id'     => 1,
            'email'       => $this->cred['email'],
            'message'     => 'hola',
        ]);

        $respuesta->assertStatus(403);
        $this->assertSame('comprador_de_prueba_solo_lectura', $respuesta->json('codigo'), $metodo.' '.$ruta);
        $this->assertSame($pedidos, Order::where('user_id', $this->a['comercio']->id)->count(), 'No se creó ningún pedido.');
        Bus::assertNothingDispatched();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();

        $nuevos = $this->eventos('accion_bloqueada', $this->a['comercio']->id)->slice($bloqueos);
        $this->assertCount(1, $nuevos, 'Un evento `accion_bloqueada` por request.');
        $this->assertStringContainsString($metodo, (string) $nuevos->first()->detail);
        $this->assertStringContainsString(ltrim(parse_url($ruta, PHP_URL_PATH), '/'), (string) $nuevos->first()->detail);
    }

    /**
     * CA4: la identidad de checkout (`checkout_buyer_id` en sesión, sin login) tampoco crea pedidos.
     */
    public function test_identidad_de_checkout_tampoco_crea_pedido()
    {
        $carrito = Cart::create(['buyer_id' => $this->cred['buyer']->id, 'user_id' => $this->a['comercio']->id, 'total' => 100]);

        Bus::fake();
        Mail::fake();

        // El checkout de invitado con el email de prueba (POST /api/buyer): no puede terminar en pedido.
        $this->json('POST', '/api/buyer', [
            'email'       => $this->cred['email'],
            'password'    => $this->cred['password'],
            'commerce_id' => $this->a['comercio']->id,
        ]);

        // Con la identidad de checkout en la sesión (como la deja ese paso), el pedido se corta.
        $respuesta = $this->withSession([
                'checkout_buyer_id' => $this->cred['buyer']->id,
                'carritos_propios'  => [$carrito->id],
            ])
            ->json('POST', '/api/orders', [
                'cart_id'     => $carrito->id,
                'commerce_id' => $this->a['comercio']->id,
                'address'     => 'San Martín 100',
            ]);

        $respuesta->assertStatus(403);
        $this->assertSame('comprador_de_prueba_solo_lectura', $respuesta->json('codigo'));
        $this->assertSame(0, Order::where('user_id', $this->a['comercio']->id)->count(), 'orders del comercio sigue en 0.');
        Bus::assertNothingDispatched();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertGreaterThanOrEqual(1, $this->eventos('accion_bloqueada', $this->a['comercio']->id)->count());
    }

    /**
     * CA4: recuperar la clave del comprador de prueba (manda un mail) se niega.
     */
    public function test_no_pide_recuperar_clave()
    {
        Mail::fake();
        Notification::fake();

        $respuesta = $this->json('POST', '/password-reset/send-verification-code', [
            'email'       => $this->cred['email'],
            'commerce_id' => $this->a['comercio']->id,
        ]);

        $respuesta->assertStatus(403);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
        $this->assertGreaterThanOrEqual(1, $this->eventos('accion_bloqueada', $this->a['comercio']->id)->count(),
            'El intento queda auditado.');
    }

    /**
     * CA4: el seguimiento de comportamiento se ignora (204) y no escribe filas ni ensucia la auditoría.
     * Control: el mismo envío de un comprador real SÍ escribe.
     */
    public function test_tracking_se_ignora()
    {
        if (!DB::getSchemaBuilder()->hasTable('buyer_tracking_events') || !DB::getSchemaBuilder()->hasTable('extencion_empresa_user')) {
            $this->markTestSkipped('Faltan las tablas de seguimiento de compradores de empresa-api en esta base.');
        }

        // El comercio tiene prendida la extensión de seguimiento (si no, nadie escribe y no se prueba nada).
        $extension_id = DB::table('extencion_empresas')->where('slug', 'tracking_buyers')->value('id');
        if (is_null($extension_id)) {
            $extension_id = DB::table('extencion_empresas')->insertGetId([
                'name' => 'Seguimiento de compradores en la tienda', 'slug' => 'tracking_buyers',
                'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);
        }
        DB::table('extencion_empresa_user')->insert([
            'extencion_empresa_id' => $extension_id, 'user_id' => $this->a['comercio']->id,
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);

        $lote = function ($visitante) {
            return [
                'commerce_id' => $this->a['comercio']->id,
                'events'      => [[
                    'event_type' => 'product_view',
                    'visitor_id' => $visitante,
                    'session_id' => $visitante,
                    'article_id' => $this->a['disponible']->id,
                    'dwell_ms'   => 1500,
                ]],
            ];
        };
        $filas = function () {
            return DB::table('buyer_tracking_events')->where('user_id', $this->a['comercio']->id)->count();
        };

        // Control: un comprador real sí deja su fila.
        $real = $this->compradorReal($this->a['comercio']);
        $this->iniciarSesion($real->email, 'clave-de-comprador-real', $this->a['comercio']->id)->assertStatus(200);
        $this->pedirConSesion('POST', '/api/buyer-tracking/events', $lote((string) \Illuminate\Support\Str::uuid()))->assertStatus(204);
        $this->assertSame(1, $filas(), 'Control: el comprador real escribe su evento.');
        $this->pedirConSesion('POST', '/logout');
        session()->flush();

        // El de prueba: 204 y ninguna fila nueva.
        $this->iniciarSesion($this->cred['email'], $this->cred['password'], $this->a['comercio']->id)->assertStatus(200);
        $bloqueos = $this->eventos('accion_bloqueada', $this->a['comercio']->id)->count();

        $this->pedirConSesion('POST', '/api/buyer-tracking/events', $lote((string) \Illuminate\Support\Str::uuid()))->assertStatus(204);

        $this->assertSame(1, $filas(), 'El comprador de prueba no escribe eventos de seguimiento.');
        $this->assertSame($bloqueos, $this->eventos('accion_bloqueada', $this->a['comercio']->id)->count(),
            'El lote de seguimiento (cada 5 s) no se audita como bloqueo.');
    }

    /**
     * CA4: un comprador real del mismo comercio no recibe el código nuevo en la misma ruta.
     * Contraste en el mismo test: el de prueba SÍ se corta en `POST /api/orders`.
     */
    public function test_comprador_real_no_se_ve_afectado()
    {
        $real = $this->compradorReal($this->a['comercio']);

        // El de prueba, en esa ruta, se corta (sin esto el test pasaría igual sin la función).
        $this->iniciarSesion($this->cred['email'], $this->cred['password'], $this->a['comercio']->id)->assertStatus(200);
        $this->pedirConSesion('POST', '/api/orders', ['cart_id' => 1, 'commerce_id' => $this->a['comercio']->id])
            ->assertStatus(403)
            ->assertJsonPath('codigo', 'comprador_de_prueba_solo_lectura');
        $this->pedirConSesion('POST', '/logout');
        session()->flush();

        // El real, con la misma request, no recibe ese código (lo que conteste el controller es otra historia).
        $this->iniciarSesion($real->email, 'clave-de-comprador-real', $this->a['comercio']->id)->assertStatus(200);
        $respuesta = $this->pedirConSesion('POST', '/api/orders', ['cart_id' => 1, 'commerce_id' => $this->a['comercio']->id]);

        $this->assertNotSame('comprador_de_prueba_solo_lectura', (json_decode($respuesta->getContent(), true)['codigo'] ?? null));
        $this->assertNotSame('acceso_de_prueba_no_vigente', (json_decode($respuesta->getContent(), true)['codigo'] ?? null));
        $this->assertSame(0, $this->eventos('login', $this->a['comercio']->id)->where('buyer_id', $real->id)->count(),
            'Al comprador real no se le audita nada de prueba.');
    }
}
