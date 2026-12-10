<?php

namespace Tests\Feature\Autopartes;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * CA8 (a) — un comercio SIN la extension `compatibilidad_vehiculos` se comporta como la tienda 1.6.9.
 *
 * - `commerce.vehicle_autoparts` es false (y `vehicle_compatibility` tambien).
 * - Los endpoints nuevos no existen para el: `catalog` y `autoparts` dan 404 y `buyer/vehicles` da
 *   422 `sin_vehiculos`.
 * - Un listado con `vehicle_version_id` (o con todo el filtro) devuelve lo mismo que sin ningun
 *   parametro: la tienda comun nunca filtra por vehiculo.
 *
 * Con la extension y el esquema viejo: `SinEsquemaDeAutopartesTest`.
 */
class SinAutopartesTest extends TestCase
{
    use ArmaAutopartes;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->olvidar_las_memorias_de_autopartes();
    }

    protected function tearDown(): void
    {
        $this->olvidar_las_memorias_de_autopartes();

        parent::tearDown();
    }

    /**
     * La tienda comun: capacidad apagada, endpoints nuevos cerrados y listados sin filtro.
     *
     * @return void
     */
    public function test_shop_without_extension_behaves_like_169()
    {
        // Mismo escenario de articulos pero SIN la extension (no se llama a enable_vehicles).
        $this->armarFerretotal();
        $shop = $this->comercio;
        $articulo = $this->habilitado;
        $comprador = $this->comprador_con_cuenta($shop);

        // El catalogo existe en la base (puede ser de una extension quitada despues): da igual.
        $this->armar_catalogo_de_vehiculos($shop);
        $this->add_fitment($articulo, $this->gol_id, 2008, 2012);
        $this->add_code($articulo, 'ABC-1');

        $this->getJson("/api/commerce/{$shop->id}")->assertOk()
            ->assertJsonPath('commerce.vehicle_compatibility', false)
            ->assertJsonPath('commerce.vehicle_plate_lookup', false)
            ->assertJsonPath('commerce.vehicle_autoparts', false);

        // Endpoints publicos nuevos.
        $this->getJson("/api/vehicle-compatibility/{$shop->id}/catalog")->assertNotFound()
            ->assertJsonPath('message', 'El catálogo de vehículos no está disponible.');
        $this->getJson("/api/vehicle-compatibility/{$shop->id}/catalog?brand_id={$this->vw_brand_id}")->assertNotFound();
        $this->getJson("/api/articles/autoparts/{$articulo->id}/{$shop->id}")->assertNotFound();

        // La patente con scope se comporta como la patente de 1.6.9 sin capacidad: 404.
        $this->postJson("/api/vehicle-compatibility/{$shop->id}/plate", ['plate' => 'AB123CD', 'scope' => 'catalog'])->assertNotFound();

        // Mis vehiculos: el comprador con cuenta recibe 422 `sin_vehiculos` en todo.
        $this->actingAs($comprador, 'buyer');
        $this->getJson('/api/buyer/vehicles')->assertStatus(422)->assertJsonPath('codigo', 'sin_vehiculos');
        $this->postJson('/api/buyer/vehicles', ['model_id' => $this->gol_id, 'year' => 2010])
            ->assertStatus(422)->assertJsonPath('codigo', 'sin_vehiculos')
            ->assertJsonPath('message', 'Esta tienda todavía no permite guardar vehículos.');
        $this->putJson('/api/buyer/vehicles/1', ['alias' => 'x'])->assertStatus(422)->assertJsonPath('codigo', 'sin_vehiculos');
        $this->deleteJson('/api/buyer/vehicles/1')->assertStatus(422)->assertJsonPath('codigo', 'sin_vehiculos');
        $this->assertSame(0, DB::table('buyer_vehicles')->where('buyer_id', $comprador->id)->count());
        $this->comoVisitante();

        // Los listados: con o sin los parametros de vehiculo, lo mismo.
        $urls = [
            "/api/articles/featured-last-uploads/{$shop->id}",
            "/api/articles/from-category/{$this->herramientas->id}/0/0/0/a-z/{$shop->id}",
            "/api/articles/from-brand/{$this->marca_habilitada}/a-z/{$shop->id}",
            "/api/articles/search/Catalogo/{$shop->id}",
        ];

        foreach ($urls as $url) {
            $sin_nada = $this->getJson("$url?page=1")->assertOk()->json('articles.data');
            $this->assertNotEmpty($sin_nada, $url);

            foreach ([
                "vehicle_version_id={$this->version_16_id}",
                "vehicle_model_id={$this->palio_id}&vehicle_year=2003&vehicle_version_id={$this->version_14_id}",
            ] as $filtro) {
                $con_filtro = $this->getJson("$url?page=1&$filtro")->assertOk()->json('articles.data');

                $this->assertSame(
                    $this->idsDe($sin_nada),
                    $this->idsDe($con_filtro),
                    "$url con [$filtro] devuelve lo mismo que sin parametros"
                );
            }
        }
    }
}
