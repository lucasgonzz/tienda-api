<?php

namespace Tests\Feature\CompradorDePrueba;

use App\Buyer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * CA5 — Denegación en la tienda B y aislamiento entre comercios de la misma base.
 *
 * El riesgo central de la misión: que la autorización de un comercio sirva en otro. Los dos
 * comercios (A y B) comparten base y tabla `buyers`, así que el aislamiento lo tiene que garantizar
 * la lógica (login + corte por request), no la separación física.
 */
class AislamientoEntreComerciosTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCompradorDePrueba;

    /** @var array */
    private $a;

    /** @var array */
    private $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararCompradorDePrueba();
        $this->a = $this->armarTienda('A');
        $this->b = $this->armarTienda('B');
    }

    protected function tearDown(): void
    {
        $this->limpiarCompradorDePrueba();

        parent::tearDown();
    }

    /**
     * CA5(a): el comprador de A con `commerce_id`=B recibe 403 sin cuerpo y queda sin sesión.
     */
    public function test_login_en_otro_comercio_se_niega()
    {
        $cred = $this->crearCompradorDePrueba($this->a['comercio']);

        // Control: en su tienda entra.
        $this->iniciarSesion($cred['email'], $cred['password'], $this->a['comercio']->id)->assertStatus(200);
        $this->pedirConSesion('POST', '/logout');
        Auth::forgetGuards();
        session()->flush();

        $respuesta = $this->iniciarSesion($cred['email'], $cred['password'], $this->b['comercio']->id);

        $respuesta->assertStatus(403);
        $this->assertSame('', $respuesta->getContent(), '403 sin cuerpo: no se distingue de una clave mala.');
        Auth::forgetGuards();
        $this->assertFalse(Auth::guard('buyer')->check(), 'No queda ningún usuario en el guard.');

        $denegados = $this->eventos('login_denegado')->where('detail', 'otro_comercio');
        $this->assertGreaterThanOrEqual(1, $denegados->count(), 'Evento `login_denegado` con detalle `otro_comercio`.');
        $this->assertSame((int) $cred['buyer']->id, (int) $denegados->first()->buyer_id);
    }

    /**
     * CA5(b): con la sesión de A, las rutas de B se niegan con su código; las de A siguen andando.
     */
    public function test_sesion_de_a_no_sirve_en_rutas_de_b()
    {
        $cred = $this->crearCompradorDePrueba($this->a['comercio']);
        $this->iniciarSesion($cred['email'], $cred['password'], $this->a['comercio']->id)->assertStatus(200);

        $rutas = ['/api/orders/current/', '/api/carts/last-cart/', '/api/client-offers/'];

        foreach ($rutas as $ruta) {
            // Control: la misma ruta con su propio comercio NO se corta por aislamiento.
            $propia = $this->pedirConSesion('GET', $ruta.$this->a['comercio']->id);
            $this->assertNotContains($propia->status(), [401, 403], $ruta.'A: la ruta de su propia tienda sigue andando.');

            $ajena = $this->pedirConSesion('GET', $ruta.$this->b['comercio']->id);
            $ajena->assertStatus(403);
            $this->assertSame('comprador_de_prueba_otro_comercio', $ajena->json('codigo'), $ruta.'B');
        }

        $this->assertGreaterThanOrEqual(3, $this->eventos('otro_comercio')->count(), 'Un evento `otro_comercio` por intento.');
    }

    /**
     * CA5(c): si el buyer se muda de comercio a mano, el grant (que es de A) deja de servir.
     */
    public function test_grant_de_a_no_sirve_si_el_buyer_cambia_de_comercio()
    {
        $cred = $this->crearCompradorDePrueba($this->a['comercio']);
        $this->iniciarSesion($cred['email'], $cred['password'], $this->a['comercio']->id)->assertStatus(200);
        $this->pedirConSesion('GET', '/api/user')->assertStatus(200);

        Buyer::where('id', $cred['buyer']->id)->update(['user_id' => $this->b['comercio']->id]);

        $respuesta = $this->pedirConSesion('GET', '/api/user');

        $respuesta->assertStatus(401);
        $this->assertSame('acceso_de_prueba_no_vigente', $respuesta->json('codigo'));
    }

    /**
     * CA5(d): el comprador de prueba de B tampoco entra en A.
     */
    public function test_comprador_de_prueba_de_b_no_entra_en_a()
    {
        $cred_b = $this->crearCompradorDePrueba($this->b['comercio']);

        $respuesta = $this->iniciarSesion($cred_b['email'], $cred_b['password'], $this->a['comercio']->id);

        $respuesta->assertStatus(403);
        Auth::forgetGuards();
        $this->assertFalse(Auth::guard('buyer')->check());
        $this->assertGreaterThanOrEqual(1, $this->eventos('login_denegado')->where('detail', 'otro_comercio')->count());

        // Control: en su tienda B sí entra.
        $this->iniciarSesion($cred_b['email'], $cred_b['password'], $this->b['comercio']->id)->assertStatus(200);
    }

    /**
     * CA5(e): un buyer con el dominio de prueba pero SIN autorización (base copiada sin la tabla de
     * grants) no entra, y una sesión que ya tuviera se corta.
     */
    public function test_dominio_de_prueba_sin_grant_no_entra()
    {
        $huerfano = Buyer::create([
            'name'     => 'Huérfano de prueba',
            'email'    => 'cp-huerfano-'.uniqid().self::DOMINIO_DE_PRUEBA,
            'password' => bcrypt('clave-del-huerfano'),
            'user_id'  => $this->a['comercio']->id,
        ]);

        // Login: 403 aunque la contraseña sea correcta.
        $this->iniciarSesion($huerfano->email, 'clave-del-huerfano', $this->a['comercio']->id)->assertStatus(403);
        Auth::forgetGuards();
        $this->assertFalse(Auth::guard('buyer')->check());
        $this->assertGreaterThanOrEqual(1, $this->eventos('login_denegado')->where('detail', 'no_vigente')->count(),
            'Evento `login_denegado` con detalle `no_vigente`.');

        // Sesión previa (abierta antes de que existiera el control): se corta en la siguiente request.
        $respuesta = $this->actingAs($huerfano, 'buyer')->json('GET', '/api/user');

        $respuesta->assertStatus(401);
        $this->assertSame('acceso_de_prueba_no_vigente', $respuesta->json('codigo'));
        $cortadas = $this->eventos('sesion_cortada')->where('detail', 'sin_autorizacion');
        $this->assertGreaterThanOrEqual(1, $cortadas->count(), 'Evento `sesion_cortada` con detalle `sin_autorizacion`.');
    }
}
