<?php

namespace Tests\Feature\CompradorDePrueba;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * CA7 — Compatibilidad: tienda nueva con una empresa vieja (sin las tablas nuevas).
 *
 * Se simula apuntando `comprador_prueba.tabla_grants` a una tabla inexistente. Para un comprador real
 * nada cambia respecto de hoy; los comandos se niegan con código 1 y el aviso de actualizar el
 * sistema de empresa, sin escribir nada.
 *
 * ⚠️ El helper de la lógica memoiza `esquema_disponible()` por proceso; tiene que memoizar por nombre
 * de tabla (o poder olvidarse) para que este test, que cambia la config, no dependa del orden en que
 * corren los demás.
 */
class SinEsquemaTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCompradorDePrueba;

    /** @var array */
    private $a;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararCompradorDePrueba();
        $this->a = $this->armarTienda('A');
    }

    protected function tearDown(): void
    {
        $this->limpiarCompradorDePrueba();

        parent::tearDown();
    }

    /**
     * Apunta la configuración a una tabla que no existe. Antes comprueba que la configuración de la
     * función existe y trae el nombre de la tabla real: sin ella el test no estaría probando «el
     * esquema falta», sino «la función no existe».
     *
     * @return void
     */
    private function simularEmpresaVieja()
    {
        $this->assertSame(self::TABLA_GRANTS, config('comprador_prueba.tabla_grants'),
            'config/comprador_prueba.php tiene que declarar tabla_grants = test_buyer_grants.');

        config(['comprador_prueba.tabla_grants' => 'tabla_que_no_existe_en_empresa_vieja']);
    }

    /**
     * CA7: login, `/api/user` y pedidos de un comprador real: igual que hoy.
     */
    public function test_comprador_real_igual_que_hoy()
    {
        $this->simularEmpresaVieja();
        $real = $this->compradorReal($this->a['comercio']);

        $this->iniciarSesion($real->email, 'clave-de-comprador-real', $this->a['comercio']->id)->assertStatus(200);
        $this->pedirConSesion('GET', '/api/user')->assertStatus(200);

        $pedido = $this->pedirConSesion('POST', '/api/orders', ['cart_id' => 1, 'commerce_id' => $this->a['comercio']->id]);
        $this->assertNotSame('comprador_de_prueba_solo_lectura', (json_decode($pedido->getContent(), true)['codigo'] ?? null), 'Sin esquema no existe el código nuevo.');
        $this->assertNotSame('acceso_de_prueba_no_vigente', (json_decode($pedido->getContent(), true)['codigo'] ?? null));
    }

    /**
     * CA7: los cuatro comandos salen con 1, avisan qué hacer y no escriben nada.
     */
    public function test_comandos_se_niegan_sin_esquema()
    {
        $this->simularEmpresaVieja();

        $archivo = $this->directorio_salida.'/sin-esquema.json';
        $comandos = [
            'comprador-prueba:crear' => [
                '--comercio'       => $this->a['comercio']->id,
                '--autorizado-por' => 'lucas@test',
                '--motivo'         => 'probar sin esquema',
                '--dias'           => 7,
                '--salida'         => $archivo,
            ],
            'comprador-prueba:revocar'          => ['--grant' => 1, '--por' => 'lucas@test', '--motivo' => 'sin esquema'],
            'comprador-prueba:listar'           => [],
            'comprador-prueba:fixtures-locales' => [],
        ];

        $buyers = $this->filasDe('buyers');
        $usuarios = $this->filasDe('users');
        $articulos = $this->filasDe('articles');

        foreach ($comandos as $comando => $parametros) {
            $codigo = Artisan::call($comando, $parametros);

            $this->assertSame(1, $codigo, $comando.' sale con código 1 sin el esquema.');
            $this->assertStringContainsString('actualizá el sistema (empresa)', Artisan::output(), $comando);
        }

        $this->assertFileDoesNotExist($archivo, 'No se escribió ninguna credencial.');
        $this->assertSame($buyers, $this->filasDe('buyers'), 'Ningún buyer nuevo.');
        $this->assertSame($usuarios, $this->filasDe('users'), 'Ningún comercio nuevo.');
        $this->assertSame($articulos, $this->filasDe('articles'), 'Ningún artículo nuevo.');
    }
}
