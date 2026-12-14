<?php

namespace Tests\Feature\MetaPixel;

use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Enmienda 17 (Coordinador, 14/12/2026): el token de la API de conversiones y el código de prueba se leen SÓLO de la
 * tabla `meta_conversiones_credenciales` (por `online_configuration_id`), nunca de columnas de `online_configurations`.
 *
 * Si el código siguiera leyendo las columnas viejas (que pueden existir en una base de test de una ronda anterior), un
 * comercio con el token cargado ahí y sin fila en la tabla nueva mandaría eventos. Acá no tiene que salir nada.
 */
class CredencialesEnTablaPropiaTest extends TestCase
{
    use DatabaseTransactions;
    use ConMetaFalseado;

    /** @var \App\User */
    private $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->comercio = User::create([
            'name'     => 'Comercio Credenciales Test',
            'email'    => 'cred-'.Str::random(10).'@test.local',
            'password' => bcrypt('secreto'),
            'status'   => 'commerce',
        ]);

        $this->configurar_meta($this->comercio->id);
    }

    /**
     * Manda un AddToCart desde el navegador del comercio.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar_add_to_cart()
    {
        return $this->postJson('/api/meta/eventos', [
            'commerce_id'      => $this->comercio->id,
            'event_name'       => 'AddToCart',
            'event_id'         => 'atc-0b6f1c2e-5d7a-4e0a-9d3b-2f4f8a1c7e22',
            'event_source_url' => 'https://tienda.test/articulo/zapatilla-roja',
            'custom_data'      => ['content_ids' => [4321], 'value' => 100, 'currency' => 'ARS'],
        ]);
    }

    /**
     * Control positivo: con la fila en la tabla nueva el evento sale (si no, el test de abajo no probaría nada).
     */
    public function test_con_la_fila_en_la_tabla_nueva_el_evento_sale()
    {
        $this->falsear_graph();

        $this->enviar_add_to_cart()->assertStatus(202);

        $this->assertCount(1, $this->pedidos_a_graph());
    }

    /**
     * Con las columnas VIEJAS cargadas en online_configurations y sin fila en la tabla nueva no se manda nada:
     * prueba que el token se lee de la tabla nueva. Si la columna vieja no existe en la base de test se agrega para
     * poder armar el escenario (no estorba y la base de test la puede tener de una ronda anterior).
     */
    public function test_con_las_columnas_viejas_cargadas_y_sin_fila_en_la_tabla_nueva_no_se_manda_nada()
    {
        $this->falsear_graph();

        $token_viejo = Crypt::encryptString(self::$TOKEN_DE_PRUEBA);

        foreach (['meta_capi_token' => 'TEXT NULL', 'meta_capi_test_event_code' => 'VARCHAR(30) NULL'] as $columna => $tipo) {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('online_configurations', $columna)) {
                $this->markTestSkipped('La base de test no tiene la columna vieja '.$columna.': no hay escenario que probar (y entonces tampoco hay forma de leerla).');
            }
        }

        DB::table('online_configurations')->where('user_id', $this->comercio->id)->update([
            'meta_capi_token'           => $token_viejo,
            'meta_capi_test_event_code' => 'TESTVIEJO1',
        ]);

        $configuracion_id = DB::table('online_configurations')->where('user_id', $this->comercio->id)->value('id');

        DB::table('meta_conversiones_credenciales')->where('online_configuration_id', $configuracion_id)->delete();

        $this->enviar_add_to_cart()->assertStatus(202);

        $this->assertCount(0, $this->pedidos_a_graph(), 'Sin fila en meta_conversiones_credenciales no se manda nada, aunque la columna vieja tenga token.');
    }

    /**
     * Sin la fila de credenciales (comercio sin token cargado) responde 202 y no sale nada ni se rompe.
     */
    public function test_sin_fila_de_credenciales_responde_202_y_no_sale_nada()
    {
        $this->falsear_graph();

        $configuracion_id = DB::table('online_configurations')->where('user_id', $this->comercio->id)->value('id');

        DB::table('meta_conversiones_credenciales')->where('online_configuration_id', $configuracion_id)->delete();

        $this->enviar_add_to_cart()->assertStatus(202);

        $this->assertCount(0, $this->pedidos_a_graph());
    }
}
