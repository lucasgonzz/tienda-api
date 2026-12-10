<?php

namespace Tests\Feature\Autopartes;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * CA7 — un comprador no ve ni toca los vehiculos de otro.
 *
 * El comercio es siempre el del comprador de la sesion (`$buyer->user_id`) y nunca sale de la URL ni
 * del cuerpo. Lo ajeno responde 404 (no «prohibido»: no confirma que existe) y no se modifica.
 */
class BuyerVehiclesAuthorizationTest extends TestCase
{
    use ArmaAutopartes;
    use DatabaseTransactions;

    const RUTA = '/api/buyer/vehicles';

    /** @var \App\Buyer El comprador X, dueño del vehiculo V. */
    private $x;

    /** @var \App\Buyer El comprador Y, del mismo comercio. */
    private $y;

    /** @var int El vehiculo V del comprador X. */
    private $vehiculo_de_x;

    protected function setUp(): void
    {
        parent::setUp();

        $this->olvidar_las_memorias_de_autopartes();

        $this->armar_autopartes();
        $this->x = $this->comprador_con_cuenta($this->comercio);
        $this->y = $this->comprador_con_cuenta($this->comercio);
        $this->vehiculo_de_x = $this->saved_vehicle($this->x, ['alias' => 'Gol de X', 'is_default' => 1]);
    }

    protected function tearDown(): void
    {
        $this->olvidar_las_memorias_de_autopartes();

        parent::tearDown();
    }

    /**
     * El vehiculo V tal como esta en la base, para comprobar que no se movio.
     *
     * @return array
     */
    private function fila_de_v()
    {
        return (array) DB::table('buyer_vehicles')->where('id', $this->vehiculo_de_x)->first();
    }

    /**
     * Y no ve V en el listado y no puede editarlo, borrarlo ni marcarlo: 404 y V queda igual.
     *
     * @return void
     */
    public function test_other_buyer_cannot_list_update_delete_or_default()
    {
        $antes = $this->fila_de_v();
        $this->actingAs($this->y, 'buyer');

        $this->getJson(self::RUTA)->assertOk()->assertExactJson(['models' => []]);

        $this->putJson(self::RUTA.'/'.$this->vehiculo_de_x, ['alias' => 'Robado'])->assertNotFound();
        $this->putJson(self::RUTA.'/'.$this->vehiculo_de_x, ['is_default' => true])->assertNotFound();
        $this->deleteJson(self::RUTA.'/'.$this->vehiculo_de_x)->assertNotFound()
            ->assertJsonPath('message', 'No encontramos ese vehículo.');
        // Un id que ni siquiera es numerico tambien es 404.
        $this->putJson(self::RUTA.'/abc', ['alias' => 'x'])->assertNotFound();
        $this->deleteJson(self::RUTA.'/abc')->assertNotFound();

        $this->assertSame($antes, $this->fila_de_v(), 'V queda igual: alias, predeterminado y fila presente');

        // Marcar el predeterminado de Y no cambia el de X.
        $propio = $this->saved_vehicle($this->y, ['alias' => 'Gol de Y']);
        $this->putJson(self::RUTA.'/'.$propio, ['is_default' => true])->assertOk()->assertJsonPath('model.is_default', true);
        $this->assertSame(1, (int) $this->fila_de_v()['is_default'], 'el predeterminado de X no se toco');
        $this->assertSame(1, (int) DB::table('buyer_vehicles')->where('id', $propio)->value('is_default'));

        // Y X sigue viendo el suyo.
        $this->actingAs($this->x, 'buyer');
        $ids = array_column($this->getJson(self::RUTA)->assertOk()->json('models'), 'id');
        $this->assertSame([$this->vehiculo_de_x], array_map('intval', $ids));
    }

    /**
     * Un comprador de OTRO comercio recibe lo mismo.
     *
     * @return void
     */
    public function test_other_commerce_buyer_gets_404()
    {
        $antes = $this->fila_de_v();
        $otro_comercio = $this->comercioConTienda();
        $this->enable_vehicles($otro_comercio);
        $extrano = $this->comprador_con_cuenta($otro_comercio);
        $this->actingAs($extrano, 'buyer');

        $this->getJson(self::RUTA)->assertOk()->assertExactJson(['models' => []]);
        $this->putJson(self::RUTA.'/'.$this->vehiculo_de_x, ['alias' => 'Robado'])->assertNotFound();
        $this->putJson(self::RUTA.'/'.$this->vehiculo_de_x, ['is_default' => true])->assertNotFound();
        $this->deleteJson(self::RUTA.'/'.$this->vehiculo_de_x)->assertNotFound();

        $this->assertSame($antes, $this->fila_de_v());
    }

    /**
     * Un modelo o una version de otro comercio se rechazan con 422 `vehiculo` y no se crea nada.
     *
     * @return void
     */
    public function test_foreign_catalog_ids_are_rejected()
    {
        $otro_comercio = $this->comercioConTienda();
        $otra_marca = $this->make_brand($otro_comercio, 'Ford');
        $otro_modelo = $this->make_model($otro_comercio, $otra_marca, 'Focus');
        $otra_version = $this->make_version($otro_comercio, $otro_modelo, '2.0');
        $cantidad = DB::table('buyer_vehicles')->count();
        $this->actingAs($this->y, 'buyer');

        $modelo = $this->postJson(self::RUTA, ['model_id' => $otro_modelo, 'year' => 2012])->assertStatus(422);
        $this->assertSame('vehiculo', $modelo->json('codigo'));
        $this->assertSame(['Elegí un modelo de la lista.'], $modelo->json('errors.model_id'));

        // Una version de otro comercio, con un modelo propio.
        $version = $this->postJson(self::RUTA, ['model_id' => $this->gol_id, 'version_id' => $otra_version, 'year' => 2012])->assertStatus(422);
        $this->assertSame('vehiculo', $version->json('codigo'));
        $this->assertArrayHasKey('version_id', (array) $version->json('errors'));

        // Una version de OTRO modelo del mismo comercio tambien.
        $de_palio = $this->make_version($this->comercio, $this->palio_id, '1.0');
        $this->postJson(self::RUTA, ['model_id' => $this->gol_id, 'version_id' => $de_palio, 'year' => 2012])
            ->assertStatus(422)->assertJsonPath('codigo', 'vehiculo');

        // Una marca de otro comercio.
        $this->postJson(self::RUTA, ['brand_id' => $otra_marca, 'model_text' => 'Focus', 'year' => 2012])
            ->assertStatus(422)->assertJsonPath('codigo', 'vehiculo');

        // La marca de un modelo propio que no es la del modelo.
        $this->postJson(self::RUTA, ['brand_id' => $this->fiat_brand_id, 'model_id' => $this->gol_id, 'year' => 2012])
            ->assertStatus(422)->assertJsonPath('codigo', 'vehiculo');

        $this->assertSame($cantidad, DB::table('buyer_vehicles')->count(), 'no se creo ninguna fila');
    }

    /**
     * El cuerpo no elige dueño: `buyer_id` y `user_id` se ignoran y la fila queda con los del
     * comprador de la sesion.
     *
     * @return void
     */
    public function test_body_cannot_choose_owner()
    {
        $otro_comercio = $this->comercioConTienda();
        $this->actingAs($this->y, 'buyer');

        $creado = $this->postJson(self::RUTA, [
            'model_id' => $this->gol_id,
            'year'     => 2010,
            'buyer_id' => $this->x->id,
            'user_id'  => $otro_comercio->id,
        ])->assertStatus(201)->json('model');

        $fila = (array) DB::table('buyer_vehicles')->where('id', $creado['id'])->first();
        $this->assertSame($this->y->id, (int) $fila['buyer_id']);
        $this->assertSame($this->comercio->id, (int) $fila['user_id']);

        // Tampoco se puede mover un vehiculo propio a otro comprador editandolo.
        $this->putJson(self::RUTA.'/'.$creado['id'], ['alias' => 'Mio', 'buyer_id' => $this->x->id, 'user_id' => $otro_comercio->id])->assertOk();
        $fila = (array) DB::table('buyer_vehicles')->where('id', $creado['id'])->first();
        $this->assertSame($this->y->id, (int) $fila['buyer_id']);
        $this->assertSame($this->comercio->id, (int) $fila['user_id']);
    }

    /**
     * Sin sesion de comprador, las cuatro rutas responden 401.
     *
     * @return void
     */
    public function test_routes_require_session()
    {
        $this->getJson(self::RUTA)->assertUnauthorized();
        $this->postJson(self::RUTA, ['model_id' => $this->gol_id, 'year' => 2010])->assertUnauthorized();
        $this->putJson(self::RUTA.'/'.$this->vehiculo_de_x, ['alias' => 'x'])->assertUnauthorized();
        $this->deleteJson(self::RUTA.'/'.$this->vehiculo_de_x)->assertUnauthorized();
    }

    /**
     * La ficha de un invitado (sin contraseña ni `provider_id`) no es una cuenta: 422 `sin_cuenta`.
     *
     * @return void
     */
    public function test_guest_record_is_not_an_account()
    {
        $invitado = $this->ficha_de_invitado($this->comercio);
        $cantidad = DB::table('buyer_vehicles')->count();
        $this->actingAs($invitado, 'buyer');

        $this->getJson(self::RUTA)->assertStatus(422)->assertJsonPath('codigo', 'sin_cuenta');
        $this->postJson(self::RUTA, ['model_id' => $this->gol_id, 'year' => 2010])
            ->assertStatus(422)->assertJsonPath('codigo', 'sin_cuenta')
            ->assertJsonPath('message', 'Iniciá sesión con tu cuenta para guardar vehículos.');

        $this->assertSame($cantidad, DB::table('buyer_vehicles')->count());
    }
}
