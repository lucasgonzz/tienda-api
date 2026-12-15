<?php

namespace Tests\Feature\Seo;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Rutas, throttles, cache y consultas de las rutas nuevas de SEO (mision tienda-seo-ia, CA14 a CA16).
 *
 * Tests de aceptacion escritos ANTES de la implementacion: las tres rutas todavia no existen.
 * CA16(b) es una guarda de no-regresion y por eso pasa antes y despues.
 */
class RendimientoSeoTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaTiendaParaSeo;

    /**
     * Consultas que ejecuta la SEGUNDA peticion de una ficha (caches calientes) en el codigo de master,
     * medidas por el Programador ANTES de implementar con el mismo cuerpo del test:
     *   cc-pesado cc-php 8.4 vendor/bin/phpunit --filter test_ca16_la_ficha_no_suma_consultas_mas_que_una
     * (con una salida temporal de count($consultas) a STDERR, ya retirada; medido: 22, estable en dos corridas). La implementacion puede
     * sumar una consulta mas (la relacion `condition`).
     */
    const CONSULTAS_FICHA_EN_MASTER = 22;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armarComercio();
        Cache::flush();
    }

    /**
     * Las rutas de SEO nuevas: uri => [throttle esperado].
     *
     * @return array
     */
    public function rutasNuevas()
    {
        return [
            'llms'        => ['api/seo/llms/{commerce_id}', 'throttle:30,1,seo-llms'],
            'llms-full'   => ['api/seo/llms-full/{commerce_id}', 'throttle:20,1,seo-llms-full'],
            'feed-google' => ['api/seo/feed-google/{commerce_id}', 'throttle:20,1,seo-feed-google'],
        ];
    }

    /**
     * CA14: la ruta existe, con su throttle propio, sin el throttle general `api`, y un id no numerico es 404.
     *
     * @dataProvider rutasNuevas
     */
    public function test_ca14_ruta_con_su_throttle(string $uri, string $throttle)
    {
        $encontrada = null;
        foreach (Route::getRoutes()->getRoutes() as $ruta) {
            if ($ruta->uri() === $uri && in_array('GET', $ruta->methods(), true)) {
                $encontrada = $ruta;
            }
        }

        $this->assertNotNull($encontrada, 'Falta la ruta GET '.$uri);
        $this->assertContains($throttle, $encontrada->gatherMiddleware());
        $this->assertContains('throttle:api', $encontrada->excludedMiddleware());

        $this->get('/'.str_replace('{commerce_id}', 'abc', $uri))->assertStatus(404);
    }

    /**
     * Los dos catalogos de texto que se cachean 1 h.
     *
     * @return array
     */
    public function catalogosCacheados()
    {
        return [
            'llms-full'   => ['llms-full'],
            'feed-google' => ['feed-google'],
        ];
    }

    /**
     * CA15: dos pedidos seguidos dan lo mismo aunque cambie un articulo entre medio (cache de 1 h).
     *
     * @dataProvider catalogosCacheados
     */
    public function test_ca15_el_catalogo_sale_de_la_cache(string $endpoint)
    {
        $articulo = $this->articulo('Cache Original');
        $this->imagen($articulo, 'https://cdn.test/cache.jpg');
        $url = '/api/seo/'.$endpoint.'/'.$this->comercio->id.'?sitio='.urlencode('https://mitienda.test');

        $primera = $this->get($url);
        $primera->assertStatus(200);

        $articulo->update(['name' => 'Cache Cambiado']);
        $segunda = $this->get($url);
        $segunda->assertStatus(200);

        $this->assertStringContainsString('Cache Original', $primera->getContent());
        $this->assertSame($primera->getContent(), $segunda->getContent());
    }

    /**
     * La cantidad de consultas que ejecuta un GET, con la cache vacia antes de medir.
     *
     * @param  string  $url
     * @return int
     */
    protected function consultasDe($url)
    {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertStatus(200);
        $cantidad = count(DB::getQueryLog());
        DB::disableQueryLog();
        return $cantidad;
    }

    /**
     * CA16a: tres o doce articulos ejecutan la misma cantidad de consultas (sin N+1).
     *
     * @dataProvider catalogosCacheados
     */
    public function test_ca16_el_catalogo_no_hace_n_mas_uno(string $endpoint)
    {
        $url = '/api/seo/'.$endpoint.'/'.$this->comercio->id.'?sitio='.urlencode('https://mitienda.test');
        $categoria = $this->categoria('Lote');

        // La base ya trae articulos del comercio: se crean 3, se mide, se suman 9 y se vuelve a medir.
        for ($i = 0; $i < 3; $i++) {
            $articulo = $this->articulo('Lote Chico '.$i, ['category_id' => $categoria->id]);
            $this->imagen($articulo, 'https://cdn.test/lote'.$i.'.jpg');
        }
        $con_tres = $this->consultasDe($url);

        for ($i = 3; $i < 12; $i++) {
            $articulo = $this->articulo('Lote Grande '.$i, ['category_id' => $categoria->id]);
            $this->imagen($articulo, 'https://cdn.test/lote'.$i.'.jpg');
        }
        $con_doce = $this->consultasDe($url);

        $this->assertGreaterThan(0, $con_tres, 'El catalogo tiene que leer de la base.');
        $this->assertSame($con_tres, $con_doce, 'Sumar articulos no puede sumar consultas.');
    }

    /** CA16b: guarda de no-regresion: la ficha con caches calientes no suma mas que la consulta de `condition`. */
    public function test_ca16_la_ficha_no_suma_consultas_mas_que_una()
    {
        $articulo = $this->articulo('Ficha Rendimiento');
        $ruta = '/api/seo/pagina/'.$this->comercio->id.'?'.http_build_query([
            'ruta'  => '/articulos/'.$articulo->slug.'/'.$this->comercio->id,
            'sitio' => 'https://mitienda.test',
        ]);

        // Primera peticion: calienta las caches.
        $this->get($ruta)->assertStatus(200);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($ruta)->assertStatus(200);
        $consultas = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(self::CONSULTAS_FICHA_EN_MASTER + 1, $consultas);
    }
}
