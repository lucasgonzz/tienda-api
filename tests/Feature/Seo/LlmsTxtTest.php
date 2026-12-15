<?php

namespace Tests\Feature\Seo;

use App\Address;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * GET /api/seo/llms/{commerce_id} (mision tienda-seo-ia, CA1 y CA2): la guia en markdown que lee
 * un asistente de IA que visita la tienda (llms.txt).
 *
 * Tests de aceptacion escritos ANTES de la implementacion: hoy la ruta no existe.
 */
class LlmsTxtTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaTiendaParaSeo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armarComercio();
        // La base del slot trae una sucursal sin ciudad: se parte de cero (la transaccion lo deshace).
        Address::where('user_id', $this->comercio->id)->delete();
        Cache::flush();
    }

    /**
     * Crea la sucursal principal del comercio del test.
     *
     * @param  array  $columnas  Columnas de addresses que pisan las de default.
     * @return \App\Address
     */
    protected function sucursal(array $columnas = [])
    {
        return Address::create(array_merge([
            'user_id'         => $this->comercio->id,
            'street'          => 'Principal',
            'street_number'   => 'Mariano Larra 2506',
            'city'            => 'Córdoba',
            'province'        => 'Córdoba',
            'default_address' => 1,
        ], $columnas));
    }

    /**
     * El cuerpo de /api/seo/llms, validando 200 y text/plain. Vacia la cache antes de pedirlo
     * para que los tests que cambian la configuracion entre pedidos no lean una respuesta vieja.
     *
     * @param  string  $sitio
     * @return string
     */
    protected function llms($sitio = 'https://mitienda.test')
    {
        Cache::flush();
        $respuesta = $this->get('/api/seo/llms/'.$this->comercio->id.'?sitio='.urlencode($sitio));
        $respuesta->assertStatus(200);
        $this->assertStringStartsWith('text/plain', $respuesta->headers->get('Content-Type'));
        return $respuesta->getContent();
    }

    /** CA1: el indice con los datos del comercio, la categoria con su cantidad y los links de catalogo y sitemap. */
    public function test_ca1_indice_con_datos_del_comercio()
    {
        $this->sucursal();
        $categoria = $this->categoria('Tintos');
        $this->articulo('Malbec Indice', ['category_id' => $categoria->id]);

        $cuerpo = $this->llms();

        $this->assertStringStartsWith("# Vinoteca Test\n\n> Tienda online de Vinoteca Test", $cuerpo);
        $this->assertStringContainsString('Tienda online de Vinoteca Test en Córdoba.', $cuerpo);
        $this->assertStringContainsString('- Localidad: Córdoba', $cuerpo);
        $this->assertStringContainsString(
            '- ['.$categoria->name.'](https://mitienda.test/inicio/'.rawurlencode($this->slugRuta($categoria->name)).'): 1 producto',
            $cuerpo
        );
        $this->assertStringContainsString('(https://mitienda.test/llms-full.txt)', $cuerpo);
        $this->assertStringContainsString('(https://mitienda.test/sitemap.xml)', $cuerpo);
        $this->assertStringContainsString('- Teléfono: +54 9 342 555-1234', $cuerpo);
        $this->assertStringContainsString('- Mail: ventas@mitienda.test', $cuerpo);
        $this->assertStringContainsString('- Sitio: https://mitienda.test/', $cuerpo);
    }

    /** CA1: un comercio que no existe es 404. */
    public function test_ca1_comercio_inexistente_404()
    {
        $this->get('/api/seo/llms/999999999?sitio='.urlencode('https://mitienda.test'))->assertStatus(404);
    }

    /** CA2: Instagram valido sale; el invalido de la base de testing ('htts://...') no sale. */
    public function test_ca2_redes_validas_e_invalidas()
    {
        $this->sucursal();

        $this->configurar(['instagram' => 'https://www.instagram.com/x']);
        $this->assertStringContainsString('- Instagram: https://www.instagram.com/x', $this->llms());

        $this->configurar(['instagram' => 'htts://instagram.com']);
        $this->assertStringNotContainsString('- Instagram:', $this->llms());
    }

    /** CA2: los renglones de entrega salen segun la configuracion de la tienda. */
    public function test_ca2_entregas_segun_configuracion()
    {
        $this->sucursal();

        $this->configurar(['has_delivery' => 1, 'retiro_por_local' => 1, 'leyenda_retiro_deposito' => 0]);
        $cuerpo = $this->llms();
        $this->assertStringContainsString('- Envíos a domicilio.', $cuerpo);
        $this->assertStringContainsString('- Retiro gratis por el local: Mariano Larra 2506, Córdoba, Córdoba.', $cuerpo);

        $this->configurar(['leyenda_retiro_deposito' => 1]);
        $this->assertStringContainsString('por nuestro depósito', $this->llms());

        $this->configurar(['has_delivery' => 0, 'retiro_por_local' => 0, 'leyenda_retiro_deposito' => 0]);
        $cuerpo = $this->llms();
        $this->assertStringNotContainsString('Envíos a domicilio', $cuerpo);
        $this->assertStringNotContainsString('Retiro gratis', $cuerpo);
        $this->assertStringContainsString('- Comprá online en https://mitienda.test/', $cuerpo);
    }
}
