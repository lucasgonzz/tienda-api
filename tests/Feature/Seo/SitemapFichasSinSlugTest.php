<?php

namespace Tests\Feature\Seo;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Sitemap con fichas sin slug (mision tienda-seo-ia, CA13): un articulo online sin slug existe
 * como `/articulos/~<id>/<comercio>` y tiene que estar en el sitemap para que Google lo descubra.
 *
 * Test de aceptacion escrito ANTES de la implementacion: hoy SeoSitemap saltea los articulos sin slug.
 */
class SitemapFichasSinSlugTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaTiendaParaSeo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armarComercio();
        Cache::flush();
    }

    /**
     * Los <loc> del sitemap del comercio.
     *
     * @return string[]
     */
    protected function locs()
    {
        Cache::flush();
        $respuesta = $this->get('/api/seo/sitemap/'.$this->comercio->id.'?sitio='.urlencode('https://mitienda.test'));
        $respuesta->assertStatus(200);
        $xml = simplexml_load_string($respuesta->getContent());
        $this->assertNotFalse($xml);

        $locs = [];
        foreach ($xml->url as $url) {
            $locs[] = (string) $url->loc;
        }
        return $locs;
    }

    /** CA13: sin slug (NULL o '') entra por `~<id>`; el que tiene slug sigue entrando por su slug. */
    public function test_ca13_ficha_sin_slug_entra_por_tilde_id()
    {
        $sin_slug = $this->articulo('Sitemap Sin Slug', ['slug' => null]);
        $slug_vacio = $this->articulo('Sitemap Slug Vacio', ['slug' => '']);
        $con_slug = $this->articulo('Sitemap Con Slug');

        $locs = $this->locs();

        $this->assertContains('https://mitienda.test/articulos/~'.$sin_slug->id.'/'.$this->comercio->id, $locs);
        $this->assertContains('https://mitienda.test/articulos/~'.$slug_vacio->id.'/'.$this->comercio->id, $locs);
        $this->assertContains('https://mitienda.test/articulos/'.$con_slug->slug.'/'.$this->comercio->id, $locs);
    }
}
