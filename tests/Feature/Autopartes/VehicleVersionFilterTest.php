<?php

namespace Tests\Feature\Autopartes;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * CA2 — el catalogo y la busqueda se filtran por el vehiculo elegido, con su version.
 *
 * Las cuatro rutas de listado (portada, categoria, marca y busqueda) aceptan `vehicle_version_id`
 * junto a `vehicle_model_id` y `vehicle_year`. Reglas (R1 de la mision 15):
 *   - con version: las compatibilidades de esa version y las de «todas» (version 0);
 *   - sin version: todas las del modelo y el año;
 *   - una version de otro modelo o de otro comercio se IGNORA, sin error.
 */
class VehicleVersionFilterTest extends TestCase
{
    use ArmaAutopartes;
    use DatabaseTransactions;

    /** @var \App\Article P1: Gol 2008-2012, solo 1.6 8V. */
    private $p1;

    /** @var \App\Article P2: Gol 2008-2012, todas las versiones. */
    private $p2;

    /** @var \App\Article P3: Gol 2013-2015. */
    private $p3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->olvidar_las_memorias_de_autopartes();

        // Los tres articulos de Ferretotal no tienen vehiculos ni codigos: el filtro los deja afuera.
        $this->armarFerretotal();
        $this->enable_vehicles($this->comercio);
        $this->armar_catalogo_de_vehiculos($this->comercio);

        $this->p1 = $this->articulo_de_listado('Catalogo P1 solo 1.6');
        $this->p2 = $this->articulo_de_listado('Catalogo P2 todas');
        $this->p3 = $this->articulo_de_listado('Catalogo P3 Gol 2013');
        $this->add_fitment($this->p1, $this->gol_id, 2008, 2012, $this->version_16_id);
        $this->add_fitment($this->p2, $this->gol_id, 2008, 2012, 0);
        $this->add_fitment($this->p3, $this->gol_id, 2013, 2015);
    }

    protected function tearDown(): void
    {
        $this->olvidar_las_memorias_de_autopartes();

        parent::tearDown();
    }

    /**
     * En las cuatro rutas, la version decide entre P1 y P2 y el año entre P1/P2 y P3.
     *
     * @return void
     */
    public function test_version_filter_in_all_listings()
    {
        $casos = [
            // [filtro, ids esperados]
            ["vehicle_model_id={$this->gol_id}&vehicle_year=2010&vehicle_version_id={$this->version_16_id}", [$this->p1->id, $this->p2->id]],
            ["vehicle_model_id={$this->gol_id}&vehicle_year=2010&vehicle_version_id={$this->version_14_id}", [$this->p2->id]],
            ["vehicle_model_id={$this->gol_id}&vehicle_year=2010", [$this->p1->id, $this->p2->id]],
            ["vehicle_model_id={$this->gol_id}&vehicle_year=2014", [$this->p3->id]],
            ["vehicle_model_id={$this->gol_id}&vehicle_year=2014&vehicle_version_id={$this->version_16_id}", [$this->p3->id]],
        ];

        foreach ($this->urls_de_listado() as $nombre => $url) {
            foreach ($casos as [$filtro, $esperados]) {
                $respuesta = $this->getJson("$url?page=1&$filtro")->assertOk();

                $this->assertSame(
                    $this->ordenados($esperados),
                    $this->idsDe($respuesta->json('articles.data')),
                    "$nombre con [$filtro]"
                );
            }
        }
    }

    /**
     * Una version de otro modelo, de otro comercio, inexistente o no numerica se ignora: da lo mismo
     * que sin version. Sin el par modelo + año la version no hace nada.
     *
     * @return void
     */
    public function test_invalid_version_is_ignored()
    {
        $otro_comercio = $this->comercioConTienda();
        $otra_marca = $this->make_brand($otro_comercio, 'Volkswagen');
        $otro_modelo = $this->make_model($otro_comercio, $otra_marca, 'Gol');
        $version_ajena = $this->make_version($otro_comercio, $otro_modelo, '1.4');
        $version_de_otro_modelo = $this->make_version($this->comercio, $this->palio_id, '1.0');

        $sin_version = [$this->p1->id, $this->p2->id];
        $url = "/api/articles/featured-last-uploads/{$this->comercio->id}?page=1&vehicle_model_id={$this->gol_id}&vehicle_year=2010";

        // Contraste: una version valida del Gol SI filtra (si no, ignorar la invalida no probaria nada).
        $valida = $this->getJson("$url&vehicle_version_id={$this->version_14_id}")->assertOk();
        $this->assertSame([$this->p2->id], $this->idsDe($valida->json('articles.data')), 'la version 1.4 valida filtra');

        foreach ([$version_ajena, $version_de_otro_modelo, 999999, 'abc', 0, -3] as $version) {
            $respuesta = $this->getJson("$url&vehicle_version_id=$version")->assertOk();

            $this->assertSame(
                $this->ordenados($sin_version),
                $this->idsDe($respuesta->json('articles.data')),
                "la version [$version] se ignora"
            );
        }

        // Sin modelo y año, la version sola no filtra nada: el listado trae todo lo online del comercio.
        $sin_filtro = $this->getJson("/api/articles/featured-last-uploads/{$this->comercio->id}?page=1")->assertOk();
        $solo_version = $this->getJson("/api/articles/featured-last-uploads/{$this->comercio->id}?page=1&vehicle_version_id={$this->version_14_id}")->assertOk();

        $this->assertSame($this->idsDe($sin_filtro->json('articles.data')), $this->idsDe($solo_version->json('articles.data')));
        $this->assertContains($this->habilitado->id, $this->idsDe($solo_version->json('articles.data')));
    }

    /**
     * La segunda pagina conserva `vehicle_version_id` en `next_page_url` en las cuatro rutas.
     *
     * @return void
     */
    public function test_next_page_keeps_version()
    {
        // 13 articulos mas de la misma marca/categoria/nombre: con P1 y P2 son mas de una pagina (12).
        for ($i = 1; $i <= 13; $i++) {
            $extra = $this->articulo_de_listado("Catalogo Extra $i");
            $this->add_fitment($extra, $this->gol_id, 2008, 2012, $this->version_16_id);
        }

        $filtro = "vehicle_model_id={$this->gol_id}&vehicle_year=2010&vehicle_version_id={$this->version_16_id}";

        foreach ($this->urls_de_listado() as $nombre => $url) {
            $primera = $this->getJson("$url?page=1&$filtro")->assertOk();
            $siguiente = (string) $primera->json('articles.next_page_url');

            $this->assertNotSame('', $siguiente, "$nombre tiene segunda pagina");
            $this->assertStringContainsString("vehicle_version_id={$this->version_16_id}", $siguiente, $nombre);
            $this->assertStringContainsString("vehicle_model_id={$this->gol_id}", $siguiente, $nombre);

            // Sin version, la URL de paginacion no suma la clave.
            $sin_version = $this->getJson("$url?page=1&vehicle_model_id={$this->gol_id}&vehicle_year=2010")->assertOk();
            $this->assertStringNotContainsString('vehicle_version_id', (string) $sin_version->json('articles.next_page_url'), $nombre);
        }
    }

    /**
     * Las cuatro rutas de listado de la tienda.
     *
     * @return array nombre => url sin query
     */
    private function urls_de_listado()
    {
        $c = $this->comercio->id;

        return [
            'portada'   => "/api/articles/featured-last-uploads/$c",
            'categoria' => "/api/articles/from-category/{$this->herramientas->id}/0/0/0/a-z/$c",
            'marca'     => "/api/articles/from-brand/{$this->marca_habilitada}/a-z/$c",
            'busqueda'  => "/api/articles/search/Catalogo/$c",
        ];
    }

    /**
     * Un articulo online, destacado, de la categoria y la marca que recorren las cuatro rutas.
     *
     * @param  string  $nombre
     * @return \App\Article
     */
    private function articulo_de_listado($nombre)
    {
        return $this->articulo($this->comercio, [
            'name'            => $nombre,
            'category_id'     => $this->herramientas->id,
            'sub_category_id' => $this->taladros->id,
            'brand_id'        => $this->marca_habilitada,
        ]);
    }
}
