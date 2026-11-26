<?php

namespace Tests\Feature\CompradorDePrueba;

use App\Cart;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * CA3 — Login normal en la tienda del comercio autorizado y qué ve con un producto disponible y uno
 * agotado.
 *
 * El comprador de prueba entra por el MISMO `POST /login` de siempre (credencial del archivo 0600) y
 * la tienda le muestra el disponible (stock 5) y el agotado (stock 0) como a cualquiera, sin que
 * pueda generar pedidos (eso es SoloLecturaTest). Cada paso queda auditado.
 */
class LoginYStockTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCompradorDePrueba;

    /** @var array */
    private $a;

    /** @var array  credencial del comprador de prueba de A */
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
     * CA3: login 200 con el comprador correcto, sin hash de contraseña, y evento `login`.
     */
    public function test_login_normal_en_su_tienda()
    {
        $respuesta = $this->iniciarSesion($this->cred['email'], $this->cred['password'], $this->a['comercio']->id);

        $respuesta->assertStatus(200);
        $this->assertSame((int) $this->cred['buyer']->id, (int) $respuesta->json('buyer.id'));
        $respuesta->assertJsonMissingPath('buyer.password');
        $this->assertStringNotContainsString($this->cred['password'], $respuesta->getContent());

        $this->pedirConSesion('GET', '/api/user')->assertStatus(200);

        $logins = $this->eventos('login', $this->a['comercio']->id);
        $this->assertCount(1, $logins, 'Un evento `login` del comercio A.');
        $this->assertSame((int) $this->cred['buyer']->id, (int) $logins[0]->buyer_id);
        $this->assertSame($this->cred['grant_id'], (int) $logins[0]->grant_id);
    }

    /**
     * CA3: ficha del disponible (stock 5), de la agotada (stock 0) y listado con los dos.
     */
    public function test_ve_disponible_y_agotado()
    {
        $this->iniciarSesion($this->cred['email'], $this->cred['password'], $this->a['comercio']->id)->assertStatus(200);

        $comercio_id = $this->a['comercio']->id;

        $disponible = $this->pedirConSesion('GET', '/api/articles/'.$this->a['disponible']->slug.'/'.$comercio_id);
        $disponible->assertStatus(200);
        $this->assertSame(5, (int) $disponible->json('article.stock'), 'El disponible muestra stock 5.');

        $agotado = $this->pedirConSesion('GET', '/api/articles/'.$this->a['agotado']->slug.'/'.$comercio_id);
        $agotado->assertStatus(200);
        $this->assertSame(0, (int) $agotado->json('article.stock'), 'El agotado muestra stock 0.');

        // Con show_articles_without_stock=1 el listado de la categoría trae los dos.
        $listado = $this->pedirConSesion('GET', '/api/articles/from-category/'.$this->a['categoria']->id.'/0/0/0/a-z/'.$comercio_id);
        $listado->assertStatus(200);
        $ids = array_map('intval', array_column($listado->json('articles.data'), 'id'));
        $this->assertContains((int) $this->a['disponible']->id, $ids, 'El listado trae el disponible.');
        $this->assertContains((int) $this->a['agotado']->id, $ids, 'El listado trae el agotado.');

        // El uso quedó registrado en la autorización.
        $this->assertNotNull($this->grant($this->cred['grant_id'])->last_used_at, 'last_used_at del grant tiene fecha.');
    }

    /**
     * CA3: el carrito sí se puede cargar (no dispara mails, avisos ni cobros).
     */
    public function test_puede_cargar_el_carrito_con_el_disponible()
    {
        $this->iniciarSesion($this->cred['email'], $this->cred['password'], $this->a['comercio']->id)->assertStatus(200);

        $respuesta = $this->pedirConSesion('POST', '/api/carts', [
            'commerce_id' => $this->a['comercio']->id,
            'cart'        => [
                'articles'             => [$this->lineaDeCarrito($this->a['disponible'], 1)],
                'promociones_vinoteca' => [],
            ],
        ]);

        $this->assertGreaterThanOrEqual(200, $respuesta->status());
        $this->assertLessThan(300, $respuesta->status(), 'POST /api/carts responde 2xx: '.$respuesta->getContent());
        $this->assertSame(1, Cart::where('buyer_id', $this->cred['buyer']->id)->where('user_id', $this->a['comercio']->id)->count(),
            'El carrito quedó a nombre del comprador de prueba.');
        $this->assertCount(0, $this->eventos('accion_bloqueada', $this->a['comercio']->id), 'El carrito no se bloquea.');
    }
}
