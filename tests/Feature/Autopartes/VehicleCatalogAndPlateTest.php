<?php

namespace Tests\Feature\Autopartes;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * CA1 (parte API) — el catalogo completo de vehiculos y la patente para «Mis vehiculos».
 *
 * - E1b: `GET /api/vehicle-compatibility/{commerce}/catalog` lista TODO el catalogo del comercio
 *   (marcas, modelos, versiones), sin filtro de visibilidad: es para guardar un auto, no para
 *   comprar. Orden `name, id`.
 * - E2: `POST .../plate` con `scope=catalog` responde con los ids del catalogo completo y marca si el
 *   modelo esta o no en el catalogo (`in_catalog`). Sin `scope` la respuesta es la de 1.6.9.
 */
class VehicleCatalogAndPlateTest extends TestCase
{
    use ArmaAutopartes;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->olvidar_las_memorias_de_autopartes();

        // Un comercio con extension, catalogo completo y NINGUN articulo con vehiculos: ni el Gol ni
        // el Palio son «visibles» para el selector publico de 1.6.9.
        $this->comercio = $this->comercioConTienda();
        $this->enable_vehicles($this->comercio);
        $this->armar_catalogo_de_vehiculos($this->comercio);
    }

    protected function tearDown(): void
    {
        $this->olvidar_las_memorias_de_autopartes();

        parent::tearDown();
    }

    /**
     * Patente conocida y modelo en el catalogo: ids, nombres canonicos, año, patente y `in_catalog`.
     * Es la misma patente que 1.6.9 respondia 404 (el Gol no tiene repuestos visibles).
     *
     * @return void
     */
    public function test_plate_with_catalog_scope_returns_catalog_ids_and_plate()
    {
        $this->configure_plate_provider();
        $this->fake_plate(['AB123CD' => ['VOLKSWAGEN', 'Gol', 2010]]);
        $url = "/api/vehicle-compatibility/{$this->comercio->id}/plate";

        // La capacidad nueva se publica en el comercio.
        $this->getJson("/api/commerce/{$this->comercio->id}")->assertOk()
            ->assertJsonPath('commerce.vehicle_compatibility', true)
            ->assertJsonPath('commerce.vehicle_plate_lookup', true)
            ->assertJsonPath('commerce.vehicle_autoparts', true);

        // Sin scope: la respuesta de siempre (el Gol no tiene repuestos visibles → 404).
        $this->postJson($url, ['plate' => 'AB123CD'])->assertNotFound();

        foreach (['AB123CD', 'ab 123-cd'] as $plate) {
            $this->postJson($url, ['plate' => $plate, 'scope' => 'catalog'])->assertOk()->assertExactJson([
                'vehicle' => [
                    'brand_id'   => $this->vw_brand_id,
                    'brand'      => 'Volkswagen',
                    'model_id'   => $this->gol_id,
                    'model'      => 'Gol',
                    'version_id' => null,
                    'version'    => null,
                    'year'       => 2010,
                    'plate'      => 'AB123CD',
                    'in_catalog' => true,
                ],
            ]);
        }

        // El proveedor se consulta una sola vez: la cache es la misma para los tres pedidos.
        Http::assertSentCount(1);
    }

    /**
     * Marca conocida con modelo ausente → `brand_id` y `model_id: null`; marca ausente → todo null;
     * patente que el proveedor no conoce → 404 con el mensaje del contrato.
     *
     * @return void
     */
    public function test_plate_with_catalog_scope_partial_and_unknown_vehicle()
    {
        $this->configure_plate_provider();
        $this->fake_plate([
            'AB555CD' => ['VOLKSWAGEN', 'FOX', 2012],
            'AC777DE' => ['RENAULT', 'KANGOO', 2012],
            'ZZ999ZZ' => null,
        ]);
        $url = "/api/vehicle-compatibility/{$this->comercio->id}/plate";

        $this->postJson($url, ['plate' => 'AB555CD', 'scope' => 'catalog'])->assertOk()->assertExactJson([
            'vehicle' => [
                'brand_id'   => $this->vw_brand_id,
                'brand'      => 'Volkswagen',
                'model_id'   => null,
                'model'      => 'Fox',
                'version_id' => null,
                'version'    => null,
                'year'       => 2012,
                'plate'      => 'AB555CD',
                'in_catalog' => false,
            ],
        ]);

        $this->postJson($url, ['plate' => 'AC777DE', 'scope' => 'catalog'])->assertOk()->assertExactJson([
            'vehicle' => [
                'brand_id'   => null,
                'brand'      => 'Renault',
                'model_id'   => null,
                'model'      => 'Kangoo',
                'version_id' => null,
                'version'    => null,
                'year'       => 2012,
                'plate'      => 'AC777DE',
                'in_catalog' => false,
            ],
        ]);

        $this->postJson($url, ['plate' => 'ZZ999ZZ', 'scope' => 'catalog'])->assertNotFound()->assertExactJson([
            'message' => 'No encontramos esa patente. Cargá tu vehículo eligiendo marca, modelo y año.',
        ]);

        // Una patente invalida sigue siendo 422, con o sin scope.
        $this->postJson($url, ['plate' => 'inválida', 'scope' => 'catalog'])->assertUnprocessable();
    }

    /**
     * El catalogo completo: marcas, modelos de una marca y versiones de un modelo, ordenados por
     * nombre, sin importar si hay repuestos visibles. Lo ajeno viene vacio y los parametros mal
     * armados dan 422.
     *
     * @return void
     */
    public function test_catalog_lists_full_catalog_without_visibility_filter()
    {
        $url = "/api/vehicle-compatibility/{$this->comercio->id}/catalog";

        // Marcas: Fiat, Peugeot, Volkswagen (por nombre, no por id).
        $this->getJson($url)->assertOk()->assertExactJson(['brands' => [
            ['id' => $this->fiat_brand_id, 'name' => 'Fiat'],
            ['id' => $this->peugeot_brand_id, 'name' => 'Peugeot'],
            ['id' => $this->vw_brand_id, 'name' => 'Volkswagen'],
        ]]);

        // Modelos de la marca, aunque ningun articulo los use.
        $this->getJson("$url?brand_id={$this->vw_brand_id}")->assertOk()->assertExactJson(['models' => [
            ['id' => $this->gol_id, 'name' => 'Gol'],
        ]]);

        // Versiones del modelo, por nombre: «1.4» antes que «1.6 8V».
        $this->getJson("$url?brand_id={$this->vw_brand_id}&model_id={$this->gol_id}")->assertOk()->assertExactJson(['versions' => [
            ['id' => $this->version_14_id, 'name' => '1.4'],
            ['id' => $this->version_16_id, 'name' => '1.6 8V'],
        ]]);

        // Un modelo sin versiones.
        $this->getJson("$url?brand_id={$this->peugeot_brand_id}&model_id={$this->partner_id}")->assertOk()
            ->assertExactJson(['versions' => []]);

        // Una marca o modelo de otro comercio, o que no se corresponden entre si: coleccion vacia.
        $otro = $this->comercioConTienda();
        $otra_marca = $this->make_brand($otro, 'Ford');
        $otro_modelo = $this->make_model($otro, $otra_marca, 'Focus');
        $this->getJson("$url?brand_id=$otra_marca")->assertOk()->assertExactJson(['models' => []]);
        $this->getJson("$url?brand_id={$this->vw_brand_id}&model_id={$this->palio_id}")->assertOk()->assertExactJson(['versions' => []]);
        $this->getJson("$url?brand_id=$otra_marca&model_id=$otro_modelo")->assertOk()->assertExactJson(['versions' => []]);

        // Validacion: el modelo exige la marca, y los dos son enteros >= 1.
        $this->getJson("$url?model_id={$this->gol_id}")->assertUnprocessable();
        $this->getJson("$url?brand_id=abc")->assertUnprocessable();
        $this->getJson("$url?brand_id=0")->assertUnprocessable();
    }
}
