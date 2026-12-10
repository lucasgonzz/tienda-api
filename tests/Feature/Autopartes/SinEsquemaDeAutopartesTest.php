<?php

namespace Tests\Feature\Autopartes;

use App\Http\Controllers\Helpers\AutopartsSchemaHelper;
use App\Http\Controllers\Helpers\ContextoDeComercio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * CA8 (b) — el contrato con `empresa-api`: la tienda nueva desplegada contra una base que TODAVIA no
 * tiene el esquema de la mision 15 (autopartes): ni `vehicle_versions`, `article_reference_codes` ni
 * `buyer_vehicles`, ni `article_vehicle_compatibilities.vehicle_version_id` ni
 * `users.equivalences_share_vehicles`.
 *
 * Es el escenario normal durante dias: el esquema llega con el release de empresa y la tienda se
 * despliega por cliente. Con la extension `compatibilidad_vehiculos` y SIN el esquema nuevo todo se
 * comporta como la tienda 1.6.9, sin un solo 500:
 *   - `commerce.vehicle_compatibility = true` y `vehicle_autoparts = false`;
 *   - el filtro por modelo y año ignora `vehicle_version_id` y no hereda;
 *   - la patente con `scope=catalog` responde las cinco claves de 1.6.9;
 *   - los endpoints nuevos responden 404 o 422 `sin_vehiculos`.
 *
 * ⚠️ NO usa DatabaseTransactions: esconder el esquema es DDL (`RENAME`) y MySQL le hace commit
 * implicito a la transaccion abierta. El DDL va afuera y lo que se inserta va adentro de una
 * transaccion manual que se revierte en el `finally`. Mismo criterio que
 * `Direcciones\SinEsquemaDeDireccionesTest`.
 *
 * 🔴 El restore va en el `finally`, en el `tearDown` y en el `setUp` (por si una corrida anterior
 * murio a mitad): si el esquema quedara escondido se llevaria puesta la suite entera del slot.
 */
class SinEsquemaDeAutopartesTest extends TestCase
{
    use ArmaAutopartes;

    /** Sufijo con el que se esconden las columnas y las tablas. */
    const SUFIJO = '_escondida_test';

    /** Las columnas sueltas que crea la migracion 2026_12_15_100000 de `empresa-api`. */
    const COLUMNAS = [
        'article_vehicle_compatibilities' => ['vehicle_version_id'],
        'users'                           => ['equivalences_share_vehicles'],
    ];

    /** Las tablas de esa misma migracion. */
    const TABLAS = ['vehicle_versions', 'article_reference_codes', 'buyer_vehicles'];

    protected function setUp(): void
    {
        parent::setUp();

        // Por si una corrida anterior murio con el esquema escondido.
        $this->restaurar_el_esquema();
        $this->olvidar_las_memorias_de_autopartes();

        $this->assertTrue(Schema::hasTable('buyer_vehicles'), 'La base del slot tiene que arrancar con el esquema de autopartes.');
    }

    protected function tearDown(): void
    {
        $this->restaurar_el_esquema();
        $this->olvidar_las_memorias_de_autopartes();

        parent::tearDown();
    }

    /**
     * Con la extension y sin el esquema nuevo: se comporta como 1.6.9.
     *
     * @return void
     */
    public function test_old_schema_behaves_like_169()
    {
        $this->esconder_el_esquema();

        try {
            DB::beginTransaction();

            try {
                $comercio = $this->comercioConTienda();
                $this->enable_vehicles($comercio);
                $marca = $this->make_brand($comercio, 'Volkswagen');
                $modelo = $this->make_model($comercio, $marca, 'Gol');
                $propio = $this->articulo($comercio, ['name' => 'Catalogo Propio Gol']);
                $otro = $this->articulo($comercio, ['name' => 'Catalogo Otro']);
                $comprador = $this->comprador_con_cuenta($comercio);

                // Una compatibilidad con las columnas de 1.6.9 (sin `vehicle_version_id`).
                DB::table('article_vehicle_compatibilities')->insert([
                    'user_id'          => $comercio->id,
                    'article_id'       => $propio->id,
                    'vehicle_model_id' => $modelo,
                    'year_from'        => 2008,
                    'year_to'          => 2012,
                ]);

                // La memoria del helper se olvida antes de pedir (la guarda de clase evita un error de
                // sintaxis de ejecucion antes de que exista el helper: el caso falla por lo que mide).
                ContextoDeComercio::olvidar();
                $this->olvidar_las_memorias_de_autopartes();

                // 1. La capacidad publicada.
                $this->getJson("/api/commerce/{$comercio->id}")->assertOk()
                    ->assertJsonPath('commerce.vehicle_compatibility', true)
                    ->assertJsonPath('commerce.vehicle_autoparts', false);

                // 2. El filtro por modelo y año ignora la version y no hereda.
                $base = "/api/articles/featured-last-uploads/{$comercio->id}?page=1&vehicle_model_id=$modelo&vehicle_year=2010";
                $sin_version = $this->getJson($base)->assertOk()->json('articles.data');
                $con_version = $this->getJson("$base&vehicle_version_id=5")->assertOk()->json('articles.data');
                $this->assertSame([$propio->id], $this->idsDe($sin_version));
                $this->assertSame($this->idsDe($sin_version), $this->idsDe($con_version));

                // 3. La patente con scope responde EXACTAMENTE lo de 1.6.9 (cinco claves).
                $this->configure_plate_provider();
                $this->fake_plate(['AB123CD' => ['VOLKSWAGEN', 'Gol', 2010]]);
                $this->postJson("/api/vehicle-compatibility/{$comercio->id}/plate", ['plate' => 'AB123CD', 'scope' => 'catalog'])
                    ->assertOk()->assertExactJson([
                        'vehicle' => ['brand_id' => $marca, 'brand' => 'Volkswagen', 'model_id' => $modelo, 'model' => 'Gol', 'year' => 2010],
                    ]);

                // 4. Los endpoints nuevos: nada da 500.
                $this->getJson("/api/vehicle-compatibility/{$comercio->id}/catalog")->assertNotFound();
                $this->getJson("/api/articles/autoparts/{$propio->id}/{$comercio->id}")->assertNotFound();

                $this->actingAs($comprador, 'buyer');
                $this->getJson('/api/buyer/vehicles')->assertStatus(422)->assertJsonPath('codigo', 'sin_vehiculos');
                $this->postJson('/api/buyer/vehicles', ['model_id' => $modelo, 'year' => 2010])
                    ->assertStatus(422)->assertJsonPath('codigo', 'sin_vehiculos');
                $this->putJson('/api/buyer/vehicles/1', ['alias' => 'x'])->assertStatus(422)->assertJsonPath('codigo', 'sin_vehiculos');
                $this->deleteJson('/api/buyer/vehicles/1')->assertStatus(422)->assertJsonPath('codigo', 'sin_vehiculos');
                $this->comoVisitante();

                // El segundo articulo nunca aparece con el filtro (no tiene vehiculos).
                $this->assertNotContains($otro->id, $this->idsDe($con_version));

                // 5. La guarda de capacidad da false con las piezas escondidas.
                $this->assertFalse(AutopartsSchemaHelper::available(), 'con las piezas escondidas la guarda da false');
            } finally {
                DB::rollBack();
            }
        } finally {
            $this->restaurar_el_esquema();
        }

        AutopartsSchemaHelper::forget();
        $this->assertTrue(Schema::hasTable('buyer_vehicles'), 'la base volvio a tener el esquema');
        $this->assertTrue(Schema::hasColumn('users', 'equivalences_share_vehicles'));
        $this->assertTrue(AutopartsSchemaHelper::available(), 'con el esquema restaurado la capacidad vuelve');
    }

    /**
     * Renombra las tablas y las columnas. DDL: commit implicito, por eso va afuera de la transaccion
     * del caso.
     *
     * @return void
     */
    private function esconder_el_esquema()
    {
        foreach (self::COLUMNAS as $tabla => $columnas) {
            foreach ($columnas as $columna) {
                if (Schema::hasColumn($tabla, $columna)) {
                    DB::statement('ALTER TABLE `'.$tabla.'` RENAME COLUMN `'.$columna.'` TO `'.$columna.self::SUFIJO.'`');
                }
            }
        }

        foreach (self::TABLAS as $tabla) {
            if (Schema::hasTable($tabla)) {
                DB::statement('RENAME TABLE `'.$tabla.'` TO `'.$tabla.self::SUFIJO.'`');
            }
        }
    }

    /**
     * Devuelve tablas y columnas a su nombre. Idempotente.
     *
     * @return void
     */
    private function restaurar_el_esquema()
    {
        foreach (self::COLUMNAS as $tabla => $columnas) {
            foreach ($columnas as $columna) {
                if (Schema::hasColumn($tabla, $columna.self::SUFIJO)) {
                    DB::statement('ALTER TABLE `'.$tabla.'` RENAME COLUMN `'.$columna.self::SUFIJO.'` TO `'.$columna.'`');
                }
            }
        }

        foreach (self::TABLAS as $tabla) {
            if (Schema::hasTable($tabla.self::SUFIJO)) {
                DB::statement('RENAME TABLE `'.$tabla.self::SUFIJO.'` TO `'.$tabla.'`');
            }
        }
    }
}
