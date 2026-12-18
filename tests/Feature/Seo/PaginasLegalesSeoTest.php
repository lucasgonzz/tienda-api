<?php

namespace Tests\Feature\Seo;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Legal\ArmaComercioParaLegales;
use Tests\TestCase;

/**
 * Las paginas legales en la capa SEO (mision tienda-legales-devoluciones, CA7 a CA11): prerender con
 * el texto completo, links del footer, sitemap, llms.txt y JSON-LD con la politica de devoluciones.
 */
class PaginasLegalesSeoTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaComercioParaLegales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armarComercioLegal();
    }

    /**
     * Los `<loc>` del sitemap del comercio.
     *
     * @param  string  $sitio
     * @return array<int, string>
     */
    private function locs($sitio = 'https://mitienda.test')
    {
        Cache::flush();
        $respuesta = $this->get('/api/seo/sitemap/'.$this->comercio->id.'?sitio='.urlencode($sitio))->assertStatus(200);
        $xml = simplexml_load_string($respuesta->getContent());
        $this->assertNotFalse($xml, 'El sitemap tiene que ser XML valido.');
        $locs = [];
        foreach ($xml->url as $url) {
            $locs[] = (string) $url->loc;
        }
        return $locs;
    }

    /** CA7: /politica-de-devoluciones se prerenderiza con el texto completo, indexable y con canonica. */
    public function test_politica_de_devoluciones_prerenderizada_con_el_texto()
    {
        $pagina = $this->pagina('/politica-de-devoluciones');

        $this->assertSame(200, $pagina['estado']);
        $documento = $this->documento($this->documentos(), 'politica-de-devoluciones');
        $this->assertSame('index,follow', $pagina['robots']);
        $this->assertSame('https://mitienda.test/politica-de-devoluciones', $pagina['canonica']);
        $this->assertSame('Política de devoluciones y cambios | Vinoteca Test', $pagina['titulo']);
        $this->assertSame($documento['summary'], $pagina['descripcion']);
        $this->assertStringContainsString('<h1>Política de devoluciones y cambios</h1>', $pagina['cuerpo_html']);
        $this->assertStringContainsString('<section id="arrepentimiento">', $pagina['cuerpo_html']);
        $this->assertStringContainsString('10 días corridos', $pagina['cuerpo_html']);
        $this->assertStringContainsString('artículo 34', $pagina['cuerpo_html']);
    }

    /** CA7: terminos y privacidad ya no son el cuerpo de una linea: traen el texto completo. */
    public function test_terminos_y_privacidad_traen_su_texto()
    {
        $respuesta = $this->documentos();

        foreach (['terminos-y-condiciones', 'politica-de-privacidad'] as $slug) {
            $documento = $this->documento($respuesta, $slug);
            $pagina = $this->pagina('/'.$slug);

            $this->assertSame(200, $pagina['estado']);
            $segunda_seccion = $documento['sections'][1]['title'];
            $this->assertStringContainsString(htmlspecialchars($segunda_seccion, ENT_QUOTES, 'UTF-8'), $pagina['cuerpo_html'], 'El prerender de '.$slug.' trae el texto completo.');
            $this->assertStringNotContainsString('Términos y condiciones de Vinoteca Test.', $pagina['cuerpo_html']);
        }
    }

    /** CA7: un nombre de comercio con HTML sale escapado en el cuerpo prerenderizado. */
    public function test_nombre_con_html_sale_escapado()
    {
        \App\User::where('id', $this->comercio->id)->update(['company_name' => '<b>Vinoteca</b>']);

        $pagina = $this->pagina('/terminos-y-condiciones');

        $this->assertStringContainsString('&lt;b&gt;', $pagina['cuerpo_html']);
        $this->assertStringNotContainsString('<b>Vinoteca', $pagina['cuerpo_html']);
    }

    /** CA7: una subruta de la politica no existe: 404, como cualquier ruta desconocida. */
    public function test_subruta_es_404()
    {
        $this->assertSame(404, $this->pagina('/politica-de-devoluciones/x')['estado']);
    }

    /** CA8: el footer prerenderizado enlaza la politica, el boton de arrepentimiento y Defensa del Consumidor. */
    public function test_el_footer_enlaza_devoluciones_y_boton_de_arrepentimiento()
    {
        $pagina = $this->pagina('/');

        $this->assertSame(1, preg_match('#<footer>(.*?)</footer>#s', $pagina['cuerpo_html'], $m), 'La pagina tiene footer.');
        $footer = $m[1];

        $this->assertMatchesRegularExpression('#<a href="https://mitienda\.test/politica-de-devoluciones"[^>]*>Política de devoluciones</a>#u', $footer);
        $this->assertMatchesRegularExpression('#<a href="https://mitienda\.test/politica-de-devoluciones\#arrepentimiento"[^>]*>Botón de arrepentimiento</a>#u', $footer);
        $this->assertStringContainsString('href="https://www.argentina.gob.ar/produccion/defensadelconsumidor/formulario"', $footer);
    }

    /** CA9: el sitemap incluye las tres paginas legales; sin sitio sigue siendo un urlset vacio (no regresion). */
    public function test_el_sitemap_incluye_las_paginas_legales()
    {
        $locs = $this->locs();

        $this->assertContains('https://mitienda.test/terminos-y-condiciones', $locs);
        $this->assertContains('https://mitienda.test/politica-de-privacidad', $locs);
        $this->assertContains('https://mitienda.test/politica-de-devoluciones', $locs);

        \App\User::where('id', $this->comercio->id)->update(['online' => null]);
        $this->assertSame(0, count($this->locs('')), 'Sin sitio, el urlset sigue vacio.');
    }

    /** CA10: llms.txt enlaza la politica de devoluciones en la seccion Optional. */
    public function test_llms_enlaza_la_politica_de_devoluciones()
    {
        Cache::flush();
        $respuesta = $this->get('/api/seo/llms/'.$this->comercio->id.'?sitio='.urlencode('https://mitienda.test'))->assertStatus(200);
        $texto = $respuesta->getContent();

        $enlace = '[Política de devoluciones y cambios](https://mitienda.test/politica-de-devoluciones)';
        $this->assertStringContainsString($enlace, $texto);
        $this->assertGreaterThan(strpos($texto, '## Optional'), strpos($texto, $enlace), 'El link va dentro de la seccion Optional.');
    }

    /** CA11: el Store de la home declara la politica de devoluciones para Google (MerchantReturnPolicy). */
    public function test_el_store_declara_la_politica_de_devoluciones()
    {
        $store = $this->jsonLd($this->pagina('/'), 'Store');

        $this->assertNotNull($store, 'La home trae el JSON-LD Store.');
        $politica = $store['hasMerchantReturnPolicy'] ?? null;
        $this->assertIsArray($politica, 'El Store trae hasMerchantReturnPolicy.');
        $this->assertSame('MerchantReturnPolicy', $politica['@type']);
        $this->assertSame('AR', $politica['applicableCountry']);
        $this->assertSame('https://schema.org/MerchantReturnFiniteReturnWindow', $politica['returnPolicyCategory']);
        $this->assertSame(10, $politica['merchantReturnDays']);
        $this->assertSame('https://schema.org/FreeReturn', $politica['returnFees']);
        $this->assertSame('https://mitienda.test/politica-de-devoluciones', $politica['merchantReturnLink']);
    }
}
