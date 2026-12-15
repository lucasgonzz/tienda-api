<?php

namespace Tests\Feature\Seo;

use App\Address;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Localidad y entregas en lo que se publica para buscadores (mision tienda-seo-ia, CA10 a CA12):
 * descripciones por defecto con la ciudad, cuerpo de la ficha con "Envio y retiro" y footer con redes.
 *
 * Tests de aceptacion escritos ANTES de la implementacion. Sin ciudad cargada, los textos tienen
 * que quedar byte a byte iguales a los de hoy.
 */
class LocalidadYEntregasTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaTiendaParaSeo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armarComercio();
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
     * El HTML del footer de una pagina.
     *
     * @param  array  $pagina
     * @return string
     */
    protected function footer(array $pagina)
    {
        $this->assertSame(1, preg_match('#<footer>(.*?)</footer>#s', $pagina['cuerpo_html'], $m), 'La pagina tiene footer.');
        return $m[1];
    }

    /** CA10: la descripcion generica de la ficha suma la localidad; sin ciudad queda como hoy. */
    public function test_ca10_ficha_con_localidad_y_sin_ella()
    {
        $articulo = $this->articulo('Torrontes Joven', ['final_price' => 5000]);
        $ruta = '/articulos/'.$articulo->slug.'/'.$this->comercio->id;
        $direccion = $this->sucursal();

        $this->assertSame(
            'Torrontes Joven a $ 5.000 en Vinoteca Test, Córdoba. Comprá online con envío o retiro en el local.',
            $this->pagina($ruta)['descripcion']
        );

        // Ciudad distinta de la provincia: "Ciudad, Provincia".
        $direccion->update(['city' => 'Villa Carlos Paz', 'province' => 'Córdoba']);
        $this->assertStringContainsString(', Villa Carlos Paz, Córdoba.', $this->pagina($ruta)['descripcion']);

        // Sin ciudad: los strings de hoy (D11).
        $direccion->update(['city' => null, 'province' => null]);
        $this->assertSame(
            'Torrontes Joven a $ 5.000 en Vinoteca Test. Comprá online con envío o retiro en el local.',
            $this->pagina($ruta)['descripcion']
        );
    }

    /** CA10: el listado sin texto y la home sin meta_description suman la localidad. */
    public function test_ca10_listado_y_home_con_localidad()
    {
        $this->sucursal();
        $categoria = $this->categoria('Tintos');
        $this->articulo('Malbec Listado', ['category_id' => $categoria->id]);

        $listado = $this->pagina('/inicio/'.$this->slugRuta($categoria->name));
        $this->assertStringStartsWith($categoria->name.' en Vinoteca Test, Córdoba: ', $listado['descripcion']);

        $home = $this->pagina('/');
        $this->assertStringStartsWith('Vinoteca Test: tienda online en Córdoba.', $home['descripcion']);
    }

    /** CA11: la ficha explica envio y retiro y quien vende; con los flags en 0 no hay seccion de envio. */
    public function test_ca11_cuerpo_de_la_ficha_con_envio_y_retiro()
    {
        $this->sucursal();
        $articulo = $this->articulo('Cuerpo Ficha');
        $ruta = '/articulos/'.$articulo->slug.'/'.$this->comercio->id;

        $this->configurar(['has_delivery' => 1, 'retiro_por_local' => 1, 'leyenda_retiro_deposito' => 0]);
        $cuerpo = $this->pagina($ruta)['cuerpo_html'];
        $this->assertStringContainsString('<h2>Envío y retiro</h2>', $cuerpo);
        $this->assertStringContainsString('<li>Envíos a domicilio.</li>', $cuerpo);
        $this->assertStringContainsString('Retiro gratis por el local: Mariano Larra 2506, Córdoba, Córdoba.', $cuerpo);
        $this->assertStringContainsString('<p>Vendido por Vinoteca Test en Córdoba.</p>', $cuerpo);

        $this->configurar(['has_delivery' => 0, 'retiro_por_local' => 0]);
        $cuerpo = $this->pagina($ruta)['cuerpo_html'];
        $this->assertStringNotContainsString('<h2>Envío y retiro</h2>', $cuerpo);
        $this->assertStringContainsString('<p>Vendido por Vinoteca Test en Córdoba.</p>', $cuerpo);
    }

    /** CA11: la home tiene "Como comprar". */
    public function test_ca11_la_home_tiene_como_comprar()
    {
        $this->sucursal();
        $this->configurar(['has_delivery' => 1, 'retiro_por_local' => 1]);

        $this->assertStringContainsString('<h2>Cómo comprar</h2>', $this->pagina('/')['cuerpo_html']);
    }

    /** CA11: el nombre del comercio con HTML sale escapado en lo nuevo. */
    public function test_ca11_el_nombre_del_comercio_sale_escapado()
    {
        $this->sucursal();
        User::where('id', $this->comercio->id)->update(['company_name' => '<script>alert(1)</script>']);
        $articulo = $this->articulo('Escape Ficha');

        $cuerpo = $this->pagina('/articulos/'.$articulo->slug.'/'.$this->comercio->id)['cuerpo_html'];

        $this->assertStringContainsString('<p>Vendido por &lt;script&gt;alert(1)&lt;/script&gt; en Córdoba.</p>', $cuerpo);
        $this->assertStringNotContainsString('<script>', $cuerpo);
    }

    /** CA12: el footer prerenderizado linkea a las redes validas (rel="me") y no a las invalidas. */
    public function test_ca12_footer_con_redes()
    {
        $this->configurar(['instagram' => 'https://www.instagram.com/x', 'facebook' => 'htts://facebook.com']);

        $footer = $this->footer($this->pagina('/'));

        $this->assertStringContainsString('href="https://www.instagram.com/x" rel="me"', $footer);
        $this->assertStringNotContainsString('facebook', $footer);
    }
}
