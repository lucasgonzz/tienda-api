<?php

namespace Tests\Feature\CompradorDePrueba;

use App\Buyer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * CA6 — La revocación es efectiva también para una sesión que ya estaba abierta.
 *
 * La sesión de la tienda es un archivo (driver `file`) que no se puede borrar «por comprador» desde
 * afuera, así que el corte tiene que ocurrir en la request siguiente. La sesión previa se abre con
 * login REAL por `POST /login` (no `actingAs`); una variante con `actingAs` muestra que el corte no
 * depende de cómo se abrió.
 */
class RevocacionTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCompradorDePrueba;

    /** @var array */
    private $a;

    /** @var array */
    private $cred;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararCompradorDePrueba();
        $this->a = $this->armarTienda('A');
        $this->cred = $this->crearCompradorDePrueba($this->a['comercio']);
    }

    protected function tearDown(): void
    {
        $this->limpiarCompradorDePrueba();

        parent::tearDown();
    }

    /**
     * CA6: la MISMA sesión que andaba recibe 401 después de revocar, y el guard queda sin usuario.
     */
    public function test_revocar_corta_la_sesion_abierta()
    {
        $this->iniciarSesion($this->cred['email'], $this->cred['password'], $this->a['comercio']->id)->assertStatus(200);
        $this->pedirConSesion('GET', '/api/user')->assertStatus(200);

        $this->assertSame(0, $this->revocarCompradorDePrueba($this->cred['grant_id']));

        $respuesta = $this->pedirConSesion('GET', '/api/user');

        $respuesta->assertStatus(401);
        $this->assertSame('acceso_de_prueba_no_vigente', $respuesta->json('codigo'));
        $this->assertFalse(Auth::guard('buyer')->check(), 'Tras el corte el guard no tiene usuario.');
        Auth::forgetGuards();
        $this->assertFalse(Auth::guard('buyer')->check(), 'Y la sesión ya no lo identifica.');

        // Y sigue cortada en los pedidos siguientes (no es un corte de una sola vez).
        $this->pedirConSesion('GET', '/api/user')->assertStatus(401);

        $this->assertCount(1, $this->eventos('revocado', $this->a['comercio']->id));
        $cortadas = $this->eventos('sesion_cortada', $this->a['comercio']->id)->where('detail', 'revocado');
        $this->assertGreaterThanOrEqual(1, $cortadas->count(), 'Evento `sesion_cortada` con detalle `revocado`.');
    }

    /**
     * CA6, variante: una sesión abierta con `actingAs` se corta igual (no depende de cómo se abrió).
     */
    public function test_variante_con_acting_as_se_corta_igual()
    {
        $this->actingAs($this->cred['buyer'], 'buyer');
        $this->json('GET', '/api/user')->assertStatus(200);

        $this->assertSame(0, $this->revocarCompradorDePrueba($this->cred['grant_id']));

        $respuesta = $this->actingAs(Buyer::find($this->cred['buyer']->id), 'buyer')->json('GET', '/api/user');

        $respuesta->assertStatus(401);
        $this->assertSame('acceso_de_prueba_no_vigente', $respuesta->json('codigo'));
    }

    /**
     * CA6: revocar rota la clave y el «recordarme»: la credencial del archivo ya no sirve.
     */
    public function test_revocar_rota_clave_y_recordarme()
    {
        Buyer::where('id', $this->cred['buyer']->id)->update(['remember_token' => 'recordarme-previo-de-prueba']);
        $hash_previo = Buyer::find($this->cred['buyer']->id)->password;

        $this->assertSame(0, $this->revocarCompradorDePrueba($this->cred['grant_id']));

        $buyer = Buyer::find($this->cred['buyer']->id);
        $this->assertNotSame('recordarme-previo-de-prueba', $buyer->remember_token, 'El remember_token cambió.');
        $this->assertNotSame($hash_previo, $buyer->password, 'El hash de la contraseña cambió.');
        $this->assertFalse(Hash::check($this->cred['password'], $buyer->password), 'La clave del archivo ya no valida.');

        $this->iniciarSesion($this->cred['email'], $this->cred['password'], $this->a['comercio']->id)->assertStatus(403);
        $grant = $this->grant($this->cred['grant_id']);
        $this->assertNotNull($grant->revoked_at);
        $this->assertSame('lucas@test', $grant->revoked_by);
        $this->assertSame('fin de la verificación en un test', $grant->revoke_reason);
    }

    /**
     * CA6: un grant vencido corta la sesión igual que uno revocado, con detalle `vencido`.
     */
    public function test_vencido_corta_la_sesion()
    {
        $this->iniciarSesion($this->cred['email'], $this->cred['password'], $this->a['comercio']->id)->assertStatus(200);
        $this->pedirConSesion('GET', '/api/user')->assertStatus(200);

        DB::table(self::TABLA_GRANTS)->where('id', $this->cred['grant_id'])->update(['expires_at' => now()->subMinute()]);

        $respuesta = $this->pedirConSesion('GET', '/api/user');

        $respuesta->assertStatus(401);
        $this->assertSame('acceso_de_prueba_no_vigente', $respuesta->json('codigo'));
        $cortadas = $this->eventos('sesion_cortada', $this->a['comercio']->id)->where('detail', 'vencido');
        $this->assertGreaterThanOrEqual(1, $cortadas->count(), 'Evento `sesion_cortada` con detalle `vencido`.');

        // Un vencido tampoco vuelve a entrar con la clave (que sigue siendo la del archivo).
        $this->iniciarSesion($this->cred['email'], $this->cred['password'], $this->a['comercio']->id)->assertStatus(403);
    }

    /**
     * CA6: revocar dos veces no falla ni duplica el evento.
     */
    public function test_revocar_es_idempotente()
    {
        $this->assertSame(0, $this->revocarCompradorDePrueba($this->cred['grant_id']));
        $this->assertSame(0, $this->revocarCompradorDePrueba($this->cred['grant_id']), 'La segunda revocación también sale con 0.');

        $this->assertCount(1, $this->eventos('revocado', $this->a['comercio']->id), 'Un solo evento `revocado`.');
        $this->assertNotNull($this->grant($this->cred['grant_id'])->revoked_at);
    }
}
