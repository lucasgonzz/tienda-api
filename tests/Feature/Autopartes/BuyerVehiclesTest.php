<?php

namespace Tests\Feature\Autopartes;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * CA1 y CA4 — «Mis vehiculos» del comprador: `/api/buyer/vehicles` (E3).
 *
 * CA1: alta por patente (confirmada con los ids del catalogo) y a mano, editar el alias, cambiar el
 * predeterminado, borrar. CA4: un vehiculo fuera del catalogo se guarda con sus textos y avisa que no
 * hay repuestos (`has_parts: false`); lo escrito a mano se resuelve contra el catalogo; la validacion
 * y el tope de 10.
 *
 * El alcance por comprador y comercio (CA7) va en `BuyerVehiclesAuthorizationTest`.
 */
class BuyerVehiclesTest extends TestCase
{
    use ArmaAutopartes;
    use DatabaseTransactions;

    const RUTA = '/api/buyer/vehicles';

    /** Las claves exactas del vehiculo en la respuesta (contrato E3). */
    const CLAVES = [
        'alias', 'brand', 'brand_id', 'has_parts', 'id', 'in_catalog', 'is_default',
        'model', 'model_id', 'plate', 'version', 'version_id', 'year',
    ];

    /** @var \App\Buyer */
    private $comprador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->olvidar_las_memorias_de_autopartes();

        // El Gol 2008-2012 tiene un articulo online con stock; el Partner no tiene ninguno.
        $this->armar_autopartes();
        $this->comprador = $this->comprador_con_cuenta($this->comercio);
    }

    protected function tearDown(): void
    {
        $this->olvidar_las_memorias_de_autopartes();

        parent::tearDown();
    }

    /**
     * Recorre el ciclo completo: patente confirmada, alta a mano, editar alias, predeterminado,
     * borrar y orden del listado.
     *
     * @return void
     */
    public function test_add_by_plate_and_by_catalog_then_edit_alias_default_and_delete()
    {
        $this->configure_plate_provider();
        $this->fake_plate(['AB123CD' => ['VOLKSWAGEN', 'Gol', 2010]]);
        $this->actingAs($this->comprador, 'buyer');

        // 1. La patente da el vehiculo del catalogo para confirmar o corregir.
        $plate = $this->postJson("/api/vehicle-compatibility/{$this->comercio->id}/plate", ['plate' => 'AB123CD', 'scope' => 'catalog'])
            ->assertOk()->json('vehicle');
        $this->assertArrayHasKey('plate', $plate, 'scope=catalog devuelve la patente normalizada');
        $this->assertSame($this->gol_id, $plate['model_id']);
        $this->assertSame(2010, $plate['year']);
        $this->assertSame('AB123CD', $plate['plate']);
        $this->assertTrue($plate['in_catalog']);
        $this->assertNull($plate['version_id']);

        // 2. Se guarda con la version elegida, un alias y la patente mal escrita.
        $gol = $this->postJson(self::RUTA, [
            'brand_id'   => $plate['brand_id'],
            'model_id'   => $plate['model_id'],
            'version_id' => $this->version_16_id,
            'year'       => $plate['year'],
            'alias'      => 'Mi Gol',
            'plate'      => 'ab 123-cd',
        ])->assertStatus(201)->json('model');

        $this->assertEqualsCanonicalizing(self::CLAVES, array_keys($gol));
        $this->assertSame('Mi Gol', $gol['alias']);
        $this->assertSame('Volkswagen', $gol['brand']);
        $this->assertSame('Gol', $gol['model']);
        $this->assertSame('1.6 8V', $gol['version']);
        $this->assertSame($this->version_16_id, $gol['version_id']);
        $this->assertSame(2010, $gol['year']);
        $this->assertSame('AB123CD', $gol['plate']);
        $this->assertTrue($gol['is_default'], 'el primero queda predeterminado');
        $this->assertTrue($gol['in_catalog']);
        $this->assertTrue($gol['has_parts']);

        $fila = (array) DB::table('buyer_vehicles')->where('id', $gol['id'])->first();
        $this->assertSame('AB123CD', $fila['plate']);
        $this->assertSame(1, (int) $fila['is_default']);
        $this->assertSame($this->comercio->id, (int) $fila['user_id']);
        $this->assertSame($this->comprador->id, (int) $fila['buyer_id']);
        $this->assertSame('Volkswagen', $fila['brand_text']);
        $this->assertSame('Gol', $fila['model_text']);
        $this->assertSame('1.6 8V', $fila['version_text']);
        $this->assertSame($this->vw_brand_id, (int) $fila['vehicle_brand_id']);
        $this->assertSame($this->gol_id, (int) $fila['vehicle_model_id']);
        $this->assertSame($this->version_16_id, (int) $fila['vehicle_version_id']);

        // 3. Un segundo vehiculo, a mano desde el catalogo: no es predeterminado.
        $partner = $this->postJson(self::RUTA, [
            'brand_id' => $this->peugeot_brand_id,
            'model_id' => $this->partner_id,
            'year'     => 2015,
            'alias'    => 'Partner 2015',
        ])->assertStatus(201)->json('model');

        $this->assertFalse($partner['is_default']);
        $this->assertSame(0, (int) DB::table('buyer_vehicles')->where('id', $partner['id'])->value('is_default'));

        // 4. Editar el alias.
        $this->putJson(self::RUTA.'/'.$gol['id'], ['alias' => 'Gol de Ana'])
            ->assertOk()->assertJsonPath('model.alias', 'Gol de Ana');
        $this->assertSame('Gol de Ana', DB::table('buyer_vehicles')->where('id', $gol['id'])->value('alias'));

        // Editar NO cambia el auto: lo demas del cuerpo se ignora.
        $this->putJson(self::RUTA.'/'.$gol['id'], ['alias' => 'Gol de Ana', 'year' => 1999, 'model_id' => $this->palio_id, 'plate' => 'ZZ000ZZ'])
            ->assertOk()->assertJsonPath('model.year', 2010)->assertJsonPath('model.model_id', $this->gol_id);

        // `is_default:false` sobre el predeterminado se ignora.
        $this->putJson(self::RUTA.'/'.$gol['id'], ['is_default' => false])->assertOk()->assertJsonPath('model.is_default', true);

        // 5. Marcar el Partner como predeterminado: queda uno solo.
        $this->putJson(self::RUTA.'/'.$partner['id'], ['is_default' => true])
            ->assertOk()->assertJsonPath('model.is_default', true);
        $this->assertSame(
            [$partner['id']],
            array_map('intval', DB::table('buyer_vehicles')->where('buyer_id', $this->comprador->id)->where('is_default', 1)->pluck('id')->all())
        );

        // 6. El listado trae el predeterminado primero.
        $this->getJson(self::RUTA)->assertOk()
            ->assertJsonCount(2, 'models');
        $this->assertSame(
            [$partner['id'], $gol['id']],
            array_column($this->getJson(self::RUTA)->json('models'), 'id')
        );

        // 7. Borrar el predeterminado: el otro vuelve a serlo, y la respuesta es la lista.
        $despues = $this->deleteJson(self::RUTA.'/'.$partner['id'])->assertOk()->json('models');
        $this->assertCount(1, $despues);
        $this->assertSame($gol['id'], $despues[0]['id']);
        $this->assertTrue($despues[0]['is_default']);
        $this->assertSame(0, DB::table('buyer_vehicles')->where('id', $partner['id'])->count());
        $this->assertSame(1, (int) DB::table('buyer_vehicles')->where('id', $gol['id'])->value('is_default'));
    }

    /**
     * El vehiculo fuera del catalogo se guarda con sus textos, sin ids, y avisa que no hay repuestos.
     *
     * @return void
     */
    public function test_vehicle_outside_catalog_is_saved_with_texts()
    {
        $this->actingAs($this->comprador, 'buyer');

        $kangoo = $this->postJson(self::RUTA, ['brand_text' => 'Renault', 'model_text' => 'Kangoo', 'year' => 2012])
            ->assertStatus(201)->json('model');

        $this->assertNull($kangoo['brand_id']);
        $this->assertNull($kangoo['model_id']);
        $this->assertNull($kangoo['version_id']);
        $this->assertSame('Renault', $kangoo['brand']);
        $this->assertSame('Kangoo', $kangoo['model']);
        $this->assertFalse($kangoo['in_catalog']);
        $this->assertFalse($kangoo['has_parts']);

        $fila = (array) DB::table('buyer_vehicles')->where('id', $kangoo['id'])->first();
        $this->assertSame('Renault', $fila['brand_text']);
        $this->assertSame('Kangoo', $fila['model_text']);
        $this->assertNull($fila['vehicle_model_id']);
        $this->assertSame($this->comercio->id, (int) $fila['user_id']);
        $this->assertSame($this->comprador->id, (int) $fila['buyer_id']);

        // Una marca del catalogo con un modelo que no esta: la marca se resuelve, el modelo no.
        $fox = $this->postJson(self::RUTA, ['brand_id' => $this->vw_brand_id, 'model_text' => 'Fox', 'year' => 2012])
            ->assertStatus(201)->json('model');
        $this->assertSame($this->vw_brand_id, $fox['brand_id']);
        $this->assertNull($fox['model_id']);
        $this->assertSame('Fox', $fox['model']);
        $this->assertFalse($fox['in_catalog']);
        $this->assertFalse($fox['has_parts']);
    }

    /**
     * Lo escrito a mano se resuelve contra el catalogo por nombre normalizado (marca → modelo →
     * version), y cada nivel solo si se resolvio el anterior.
     *
     * @return void
     */
    public function test_typed_names_resolve_to_catalog()
    {
        $this->actingAs($this->comprador, 'buyer');

        $gol = $this->postJson(self::RUTA, ['brand_text' => ' volkswagen ', 'model_text' => 'GOL', 'year' => 2010])
            ->assertStatus(201)->json('model');
        $this->assertSame($this->vw_brand_id, $gol['brand_id']);
        $this->assertSame($this->gol_id, $gol['model_id']);
        $this->assertNull($gol['version_id']);
        $this->assertSame('Volkswagen', $gol['brand']);
        $this->assertSame('Gol', $gol['model']);
        $this->assertTrue($gol['in_catalog']);
        $this->assertTrue($gol['has_parts']);

        $con_version = $this->postJson(self::RUTA, [
            'brand_text' => 'Volkswagen', 'model_text' => 'Gol', 'version_text' => ' 1.6   8v ', 'year' => 2011,
        ])->assertStatus(201)->json('model');
        $this->assertSame($this->version_16_id, $con_version['version_id']);
        $this->assertSame('1.6 8V', $con_version['version']);

        // Una version que no existe no impide guardar: queda el texto, sin id.
        $sin_version = $this->postJson(self::RUTA, [
            'brand_text' => 'Volkswagen', 'model_text' => 'Gol', 'version_text' => '2.0 Turbo', 'year' => 2011,
        ])->assertStatus(201)->json('model');
        $this->assertNull($sin_version['version_id']);
        $this->assertSame('2.0 Turbo', $sin_version['version']);
        $this->assertTrue($sin_version['in_catalog']);

        // Con ids, los textos enviados se ignoran y salen del catalogo.
        $con_ids = $this->postJson(self::RUTA, [
            'model_id' => $this->gol_id, 'brand_text' => 'Inventada', 'model_text' => 'Inventado', 'year' => 2010,
        ])->assertStatus(201)->json('model');
        $this->assertSame('Volkswagen', $con_ids['brand']);
        $this->assertSame('Gol', $con_ids['model']);
        $this->assertSame($this->vw_brand_id, $con_ids['brand_id']);
    }

    /**
     * `has_parts` solo es true si hay al menos un articulo online, con stock, del comercio, que
     * cumple las reglas del filtro para ese vehiculo.
     *
     * @return void
     */
    public function test_has_parts_false_for_catalog_vehicle_without_articles()
    {
        $this->actingAs($this->comprador, 'buyer');

        // En el catalogo, pero sin repuestos cargados.
        $partner = $this->postJson(self::RUTA, ['brand_id' => $this->peugeot_brand_id, 'model_id' => $this->partner_id, 'year' => 2015])
            ->assertStatus(201)->json('model');
        $this->assertTrue($partner['in_catalog']);
        $this->assertFalse($partner['has_parts']);

        // Gol fuera del rango de años del unico repuesto (2008-2012).
        $gol_2020 = $this->postJson(self::RUTA, ['model_id' => $this->gol_id, 'year' => 2020])->assertStatus(201)->json('model');
        $this->assertFalse($gol_2020['has_parts']);

        // Gol 1.4 2010: el repuesto sirve para todas las versiones.
        $gol_14 = $this->postJson(self::RUTA, ['model_id' => $this->gol_id, 'version_id' => $this->version_14_id, 'year' => 2010])
            ->assertStatus(201)->json('model');
        $this->assertTrue($gol_14['has_parts']);

        // Un repuesto cargado pero oculto (online = 0) no cuenta.
        $oculto = $this->articulo($this->comercio, ['name' => 'Catalogo Partner Oculto', 'online' => 0]);
        $this->add_fitment($oculto, $this->partner_id, 2010, 2020);
        $partner_2 = $this->postJson(self::RUTA, ['model_id' => $this->partner_id, 'year' => 2015])->assertStatus(201)->json('model');
        $this->assertFalse($partner_2['has_parts']);

        // Con un articulo visible, el Partner pasa a tener repuestos.
        $visible = $this->articulo($this->comercio, ['name' => 'Catalogo Partner Visible']);
        $this->add_fitment($visible, $this->partner_id, 2010, 2020);
        $partner_3 = $this->postJson(self::RUTA, ['model_id' => $this->partner_id, 'year' => 2016])->assertStatus(201)->json('model');
        $this->assertTrue($partner_3['has_parts']);

        // El listado vuelve a calcularlo: el Partner de 2015 ahora tiene repuestos.
        $lista = collect($this->getJson(self::RUTA)->assertOk()->json('models'))->keyBy('id');
        $this->assertTrue($lista[$partner['id']]['has_parts']);
    }

    /**
     * Validacion (422 `vehiculo` con `errors` por campo) y tope de 10 vehiculos por comprador.
     *
     * @return void
     */
    public function test_validation_and_limit_of_ten()
    {
        $this->actingAs($this->comprador, 'buyer');
        $base = ['model_id' => $this->gol_id, 'year' => 2010];

        $casos = [
            'sin año'             => [['model_id' => $this->gol_id], 'year'],
            'año demasiado viejo' => [array_merge($base, ['year' => 1800]), 'year'],
            'año del futuro'      => [array_merge($base, ['year' => (int) date('Y') + 5]), 'year'],
            'año no numerico'     => [array_merge($base, ['year' => 'dos mil']), 'year'],
            'sin nada'            => [['year' => 2010], 'brand_text'],
            'sin modelo'          => [['brand_text' => 'Renault', 'year' => 2010], 'model_text'],
            'marca sin modelo'    => [['brand_id' => $this->vw_brand_id, 'year' => 2010], 'model_text'],
            'texto largo'         => [['brand_text' => 'Renault', 'model_text' => str_repeat('k', 81), 'year' => 2010], 'model_text'],
            'alias largo'         => [array_merge($base, ['alias' => str_repeat('a', 61)]), 'alias'],
            'patente larga'       => [array_merge($base, ['plate' => str_repeat('A', 13)]), 'plate'],
        ];

        foreach ($casos as $nombre => [$payload, $campo]) {
            $respuesta = $this->postJson(self::RUTA, $payload)->assertStatus(422);
            $this->assertSame('vehiculo', $respuesta->json('codigo'), $nombre);
            $this->assertArrayHasKey($campo, (array) $respuesta->json('errors'), $nombre);
        }

        $this->assertSame(0, DB::table('buyer_vehicles')->where('buyer_id', $this->comprador->id)->count(), 'nada se guardo');

        // El alias y la patente vacios se guardan como null.
        $vacio = $this->postJson(self::RUTA, array_merge($base, ['alias' => '   ', 'plate' => '']))->assertStatus(201)->json('model');
        $this->assertNull($vacio['alias']);
        $this->assertNull($vacio['plate']);

        // `is_default:true` en un alta desmarca al anterior.
        $nuevo = $this->postJson(self::RUTA, array_merge($base, ['is_default' => true]))->assertStatus(201)->json('model');
        $this->assertTrue($nuevo['is_default']);
        $this->assertSame(1, DB::table('buyer_vehicles')->where('buyer_id', $this->comprador->id)->where('is_default', 1)->count());

        // Hasta 10; el 11 se rechaza con el mensaje del contrato.
        for ($i = 3; $i <= 10; $i++) {
            $this->postJson(self::RUTA, array_merge($base, ['year' => 2000 + $i]))->assertStatus(201);
        }
        $this->assertSame(10, DB::table('buyer_vehicles')->where('buyer_id', $this->comprador->id)->count());

        $once = $this->postJson(self::RUTA, array_merge($base, ['year' => 2011]))->assertStatus(422);
        $this->assertSame('vehiculo', $once->json('codigo'));
        $this->assertSame('Ya tenés 10 vehículos guardados. Borrá alguno para agregar otro.', $once->json('message'));
        $this->assertSame(10, DB::table('buyer_vehicles')->where('buyer_id', $this->comprador->id)->count());
    }
}
