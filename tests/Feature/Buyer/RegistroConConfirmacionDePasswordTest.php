<?php
namespace Tests\Feature\Buyer;

use App\Buyer;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ticket de soporte #201: opción por comercio «repetir_contrasena_al_registrarse».
 * Apagada (por defecto) el registro es el de siempre; prendida exige repetir la contraseña
 * y no crea la cuenta si falta o difiere. Cubre CA5 a CA9 y CA11 del plan.
 */
class RegistroConConfirmacionDePasswordTest extends TestCase
{
    use DatabaseTransactions;

    /** Texto exacto del 422 cuando la confirmación falta o llega vacía. */
    const MENSAJE_FALTA = 'Repetí la contraseña en «Confirmar contraseña». Si no ves ese campo, recargá la página.';

    /** Texto exacto del 422 cuando la confirmación no coincide. */
    const MENSAJE_DIFIERE = 'Las contraseñas no coinciden. Escribí la misma contraseña en los dos campos.';

    /**
     * Crea un comercio; si $opcion es 0/1 también su fila de configuración online con la opción.
     * Con null no crea fila (comercio sin configuración, como RegistroPublicoTest).
     */
    protected function comercio($opcion)
    {
        $comercio = User::create(['name' => 'Comercio confirmacion', 'email' => Str::random(18).'@test.local', 'password' => bcrypt('prueba-local'), 'status' => 'commerce']);
        if ($opcion !== null) {
            DB::table('online_configurations')->insert([
                'user_id' => $comercio->id,
                'repetir_contrasena_al_registrarse' => $opcion,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        return $comercio;
    }

    /** Payload base de registro (sin confirmación). */
    protected function datos($comercio)
    {
        return ['commerce_id' => $comercio->id, 'name' => 'Persona de Prueba', 'phone' => '3519876543', 'email' => Str::random(18).'@test.local', 'password' => 'prueba-local'];
    }

    /** Verifica que se creó exactamente una cuenta válida y con sesión, sin exponer claves. */
    protected function assertCuentaCreada($respuesta, $comercio, array $datos)
    {
        $respuesta->assertStatus(201);
        $comprador = Buyer::findOrFail($respuesta->json('buyer.id'));
        $this->assertTrue(Hash::check($datos['password'], $comprador->password));
        $this->assertAuthenticatedAs($comprador, 'buyer');
        $respuesta->assertJsonMissingPath('buyer.password');
        $respuesta->assertJsonMissingPath('buyer.password_confirmation');
        $this->assertSame(1, Buyer::where('user_id', $comercio->id)->count());
    }

    /** Verifica que el 422 trae el mensaje esperado, no creó cuenta y no hay sesión. */
    protected function assertRechazado($respuesta, $comercio, $mensaje)
    {
        $respuesta->assertStatus(422)->assertJsonPath('errors.password_confirmation.0', $mensaje);
        $this->assertStringNotContainsString('Server Error', $respuesta->getContent());
        $this->assertSame(0, Buyer::where('user_id', $comercio->id)->count());
        $this->assertGuest('buyer');
    }

    // CA5
    public function test_apagada_registra_como_hoy_sin_confirmacion()
    {
        $comercio = $this->comercio(0);
        $datos = $this->datos($comercio);
        $this->assertCuentaCreada($this->postJson('/register', $datos), $comercio, $datos);
    }

    // CA5
    public function test_apagada_ignora_una_confirmacion_distinta()
    {
        $comercio = $this->comercio(0);
        $datos = $this->datos($comercio) + ['password_confirmation' => 'otra-cosa'];
        $this->assertCuentaCreada($this->postJson('/register', $datos), $comercio, $datos);
    }

    // CA6
    public function test_sin_fila_de_configuracion_registra_como_hoy()
    {
        $comercio = $this->comercio(null);
        $datos = $this->datos($comercio);
        $this->assertCuentaCreada($this->postJson('/register', $datos), $comercio, $datos);

        $otro = $this->comercio(null);
        $datos_otro = $this->datos($otro) + ['password_confirmation' => 'otra-cosa'];
        $this->assertCuentaCreada($this->postJson('/register', $datos_otro), $otro, $datos_otro);
    }

    // CA7
    public function test_activa_sin_confirmacion_es_422_con_mensaje_y_no_crea_cuenta()
    {
        $comercio = $this->comercio(1);
        $this->assertRechazado($this->postJson('/register', $this->datos($comercio)), $comercio, self::MENSAJE_FALTA);

        // Un string vacío llega como null por ConvertEmptyStringsToNull: mismo resultado.
        $vacia = $this->datos($comercio) + ['password_confirmation' => ''];
        $this->assertRechazado($this->postJson('/register', $vacia), $comercio, self::MENSAJE_FALTA);
    }

    // CA8
    public function test_activa_con_confirmacion_distinta_es_422_con_mensaje_y_no_crea_cuenta()
    {
        $comercio = $this->comercio(1);
        $distinta = $this->datos($comercio) + ['password_confirmation' => 'prueba-locaL'];
        $this->assertRechazado($this->postJson('/register', $distinta), $comercio, self::MENSAJE_DIFIERE);

        // Sin trim: un espacio final también es distinto.
        $con_espacio = $this->datos($comercio) + ['password_confirmation' => 'prueba-local '];
        $this->assertRechazado($this->postJson('/register', $con_espacio), $comercio, self::MENSAJE_DIFIERE);
    }

    // CA9
    public function test_activa_con_confirmacion_igual_crea_la_cuenta()
    {
        $comercio = $this->comercio(1);
        $datos = $this->datos($comercio) + ['password_confirmation' => 'prueba-local'];
        $this->assertCuentaCreada($this->postJson('/register', $datos), $comercio, $datos);
    }

    // CA11
    public function test_activa_no_cambia_el_inicio_de_sesion()
    {
        $comercio = $this->comercio(1);
        $email = Str::random(18).'@test.local';
        $existente = Buyer::create(['name' => 'Cuenta existente', 'phone' => '3511112222', 'email' => $email, 'password' => bcrypt('clave-existente'), 'user_id' => $comercio->id]);

        $this->postJson('/login', ['email' => $email, 'password' => 'clave-existente', 'commerce_id' => $comercio->id])
            ->assertStatus(200)
            ->assertJsonPath('buyer.id', $existente->id);
    }
}
