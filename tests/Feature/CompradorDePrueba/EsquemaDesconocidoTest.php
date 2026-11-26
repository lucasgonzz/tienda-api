<?php

namespace Tests\Feature\CompradorDePrueba;

use App\Http\Controllers\Helpers\TestBuyerAccessHelper;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Esquema DESCONOCIDO (la consulta a information_schema falla): falla cerrada sólo para el dominio de prueba.
 *
 * Distingue tres estados: el esquema existe, no existe (la consulta funcionó y faltan las tablas) o es
 * desconocido (la consulta falló: timeout o lock durante una migración). En el tercero la tienda no puede
 * leer las autorizaciones, así que el comprador de prueba (dominio reservado) se corta con 503
 * `acceso_de_prueba_no_verificable` y en el login con 403, pero los compradores comunes y los anónimos
 * pasan como siempre, y el estado desconocido NUNCA se guarda en la caché ni en el memo del proceso.
 *
 * El fallo se inyecta con un `DB::listen` que tira una excepción cuando la consulta toca
 * `information_schema.tables` (la excepción sale por el `DB::select` del helper, igual que un timeout).
 */
class EsquemaDesconocidoTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCompradorDePrueba;

    /** @var array tienda A */
    private $a;

    /** @var bool mientras sea true, toda consulta a information_schema.tables falla */
    private $fallar_consulta_de_esquema = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararCompradorDePrueba();
        $this->a = $this->armarTienda('A');

        // Un solo listener por test: falla sólo mientras la bandera esté prendida.
        DB::listen(function ($consulta) {
            if ($this->fallar_consulta_de_esquema && strpos($consulta->sql, 'information_schema.tables') !== false) {
                throw new RuntimeException('Fallo simulado de la consulta de esquema.');
            }
        });
    }

    protected function tearDown(): void
    {
        $this->fallar_consulta_de_esquema = false;
        $this->limpiarCompradorDePrueba();

        parent::tearDown();
    }

    /**
     * Cambia la configuración a nombres de tabla propios de este test para que ni el memo del proceso ni la
     * caché de otros tests (clave por base y nombres) oculten la consulta que se quiere hacer fallar.
     *
     * @return void
     */
    private function usar_nombres_de_tabla_propios()
    {
        config([
            'comprador_prueba.tabla_grants'  => 'tabla_grants_desconocida_'.uniqid(),
            'comprador_prueba.tabla_eventos' => 'tabla_eventos_desconocida_'.uniqid(),
        ]);
    }

    /**
     * Comprador de prueba con sesión previa: cuando el esquema es desconocido la request se corta con 503.
     */
    public function test_comprador_de_prueba_con_sesion_previa_recibe_503()
    {
        $cred = $this->crearCompradorDePrueba($this->a['comercio']);
        $this->iniciarSesion($cred['email'], $cred['password'], $this->a['comercio']->id)->assertStatus(200);
        $this->pedirConSesion('GET', '/api/user')->assertStatus(200);

        $this->usar_nombres_de_tabla_propios();
        $this->fallar_consulta_de_esquema = true;

        $respuesta = $this->pedirConSesion('GET', '/api/user');

        $respuesta->assertStatus(503);
        $this->assertSame('acceso_de_prueba_no_verificable', $respuesta->json('codigo'));
    }

    /**
     * El login del comprador de prueba se niega (403 sin cuerpo y sin sesión) cuando no se puede verificar.
     */
    public function test_login_de_comprador_de_prueba_se_niega()
    {
        $cred = $this->crearCompradorDePrueba($this->a['comercio']);

        $this->usar_nombres_de_tabla_propios();
        $this->fallar_consulta_de_esquema = true;

        $respuesta = $this->iniciarSesion($cred['email'], $cred['password'], $this->a['comercio']->id);

        $respuesta->assertStatus(403);
        $this->assertSame('', $respuesta->getContent());
        Auth::forgetGuards();
        $this->assertFalse(Auth::guard('buyer')->check(), 'No queda sesión abierta.');
    }

    /**
     * Un comprador real y un anónimo pasan como siempre: no se castiga a nadie por un error transitorio.
     */
    public function test_comprador_real_y_anonimo_pasan()
    {
        $real = $this->compradorReal($this->a['comercio']);
        $this->iniciarSesion($real->email, 'clave-de-comprador-real', $this->a['comercio']->id)->assertStatus(200);

        $this->usar_nombres_de_tabla_propios();
        $this->fallar_consulta_de_esquema = true;

        // Comprador real con su sesión.
        $this->pedirConSesion('GET', '/api/user')->assertStatus(200);

        // Anónimo: una ruta pública de la tienda.
        $this->pedirConSesion('POST', '/logout');
        session()->flush();
        $anonimo = $this->pedirConSesion('GET', '/api/commerce/'.$this->a['comercio']->id);
        $this->assertNotSame(503, $anonimo->status());
        $this->assertNotSame('acceso_de_prueba_no_verificable', $anonimo->json('codigo'));

        // Un login de comprador real también sigue andando.
        $this->iniciarSesion($real->email, 'clave-de-comprador-real', $this->a['comercio']->id)->assertStatus(200);
    }

    /**
     * El estado desconocido no se recuerda: ni en la caché ni en el memo; la llamada siguiente sin error
     * vuelve a evaluar bien (acá, «no existe», porque los nombres son inexistentes).
     */
    public function test_el_desconocido_no_queda_en_cache()
    {
        $this->usar_nombres_de_tabla_propios();
        $clave = TestBuyerAccessHelper::clave_de_cache_esquema();

        $this->fallar_consulta_de_esquema = true;
        $this->assertSame(TestBuyerAccessHelper::ESQUEMA_DESCONOCIDO, TestBuyerAccessHelper::esquema_estado());
        $this->assertSame(TestBuyerAccessHelper::ESQUEMA_DESCONOCIDO, TestBuyerAccessHelper::esquema_estado(), 'Sigue siendo desconocido: no hay memo.');
        $this->assertFalse(TestBuyerAccessHelper::esquema_disponible(), 'Desconocido no es «disponible».');
        $this->assertFalse(Cache::has($clave), 'El desconocido no se guarda en la caché.');

        $this->fallar_consulta_de_esquema = false;
        $this->assertSame(TestBuyerAccessHelper::ESQUEMA_NO_EXISTE, TestBuyerAccessHelper::esquema_estado(), 'Sin error se evalúa bien.');
        $this->assertTrue(Cache::has($clave), 'El «no existe» (consulta correcta) sí se guarda.');
    }
}
