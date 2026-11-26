<?php

namespace Tests\Feature\CompradorDePrueba;

use App\Buyer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * CA8 — La auditoría cuenta el recorrido completo y no guarda ningún secreto.
 *
 * Recorrido: alta, login, uso, intento en otro comercio, acción bloqueada, revocación y sesión
 * cortada. Después: hay al menos un evento de cada tipo, con comercio, comprador e IP (los que nacen
 * de un request), y ni las filas de auditoría, ni las de autorización, ni la salida de
 * `comprador-prueba:listar` contienen la contraseña, su hash, el `remember_token`, el id de la
 * sesión ni lo que viajó en la query o el cuerpo de un request bloqueado.
 */
class AuditoriaSinSecretosTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCompradorDePrueba;

    /** Marcas que NO pueden aparecer en ninguna fila de auditoría. */
    const CUERPO_SECRETO = 'CUERPO-SECRETO-4f2a';
    const QUERY_SECRETA = 'QUERY-SECRETA-9c1d';
    const CLAVE_ERRADA = 'CLAVE-ERRADA-77be';

    /** @var array */
    private $a;

    /** @var array */
    private $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararCompradorDePrueba();
        $this->a = $this->armarTienda('A');
        $this->b = $this->armarTienda('B');
    }

    protected function tearDown(): void
    {
        $this->limpiarCompradorDePrueba();

        parent::tearDown();
    }

    /**
     * Corre el recorrido completo y devuelve la credencial y todos los secretos observados.
     *
     * @return array  ['cred' => ..., 'secretos' => string[]]
     */
    private function recorridoCompleto()
    {
        $cred = $this->crearCompradorDePrueba($this->a['comercio']);

        // Un «recordarme» conocido para poder buscarlo después.
        $remember = 'recordarme-secreto-'.bin2hex(random_bytes(8));
        Buyer::where('id', $cred['buyer']->id)->update(['remember_token' => $remember]);
        $hash = Buyer::find($cred['buyer']->id)->password;

        $secretos = [$cred['password'], $hash, $remember];

        // Un intento con clave equivocada: la clave intentada tampoco se guarda.
        $this->iniciarSesion($cred['email'], self::CLAVE_ERRADA, $this->a['comercio']->id)->assertStatus(403);

        // Login real y uso.
        $login = $this->iniciarSesion($cred['email'], $cred['password'], $this->a['comercio']->id);
        $login->assertStatus(200);
        foreach ($login->headers->getCookies() as $cookie) {
            $secretos[] = $cookie->getValue();
        }
        $secretos[] = session()->getId();

        $this->pedirConSesion('GET', '/api/user')->assertStatus(200);
        $this->pedirConSesion('GET', '/api/articles/'.$this->a['disponible']->slug.'/'.$this->a['comercio']->id)->assertStatus(200);

        // Otro comercio: la ruta de B con la sesión de A, y el login con B.
        $this->pedirConSesion('GET', '/api/orders/current/'.$this->b['comercio']->id)->assertStatus(403);
        $secretos[] = session()->getId();

        // Una acción bloqueada, con secretos en la query y en el cuerpo.
        $this->pedirConSesion('POST', '/api/orders?token='.self::QUERY_SECRETA, [
            'cart_id'     => 1,
            'commerce_id' => $this->a['comercio']->id,
            'password'    => self::CUERPO_SECRETO,
        ])->assertStatus(403);

        // El comprador de B no existe como tal: el intento de login de A en B ya cubre `otro_comercio` en login.
        $this->iniciarSesion($cred['email'], $cred['password'], $this->b['comercio']->id)->assertStatus(403);

        // Revocación y sesión cortada. (Se vuelve a abrir sesión antes de revocar para tener una viva.)
        $this->iniciarSesion($cred['email'], $cred['password'], $this->a['comercio']->id)->assertStatus(200);
        $secretos[] = session()->getId();
        $this->assertSame(0, $this->revocarCompradorDePrueba($cred['grant_id']));
        $this->pedirConSesion('GET', '/api/user')->assertStatus(401);

        return ['cred' => $cred, 'secretos' => array_values(array_unique(array_filter($secretos)))];
    }

    /**
     * CA8: hay al menos un evento de cada tipo, con comercio y comprador (y la IP los de un request),
     * y `last_used_at` quedó con fecha.
     */
    public function test_recorrido_completo_queda_auditado()
    {
        $recorrido = $this->recorridoCompleto();
        $cred = $recorrido['cred'];

        $tipos_de_request = ['login', 'login_denegado', 'otro_comercio', 'accion_bloqueada', 'sesion_cortada'];
        $tipos_de_consola = ['autorizado', 'revocado'];

        foreach (array_merge($tipos_de_consola, $tipos_de_request) as $tipo) {
            $eventos = DB::table(self::TABLA_EVENTOS)->where('event', $tipo)->where('buyer_id', $cred['buyer']->id)->get();

            $this->assertGreaterThanOrEqual(1, $eventos->count(), 'Hay al menos un evento `'.$tipo.'`.');
            foreach ($eventos as $evento) {
                $this->assertSame((int) $this->a['comercio']->id, (int) $evento->owner_id, '`'.$tipo.'` trae owner_id.');
                $this->assertSame((int) $cred['grant_id'], (int) $evento->grant_id, '`'.$tipo.'` trae grant_id.');
            }
        }

        foreach ($tipos_de_request as $tipo) {
            $con_ip = DB::table(self::TABLA_EVENTOS)->where('event', $tipo)->where('buyer_id', $cred['buyer']->id)
                ->whereNotNull('ip')->count();
            $this->assertGreaterThanOrEqual(1, $con_ip, 'El evento `'.$tipo.'` registra la IP.');
        }

        $this->assertNotNull($this->grant($cred['grant_id'])->last_used_at, 'last_used_at del grant quedó con fecha.');

        // El bloqueo guarda el método y la ruta, sin query ni cuerpo.
        $bloqueo = $this->eventos('accion_bloqueada', $this->a['comercio']->id)->first();
        $this->assertStringContainsString('POST', (string) $bloqueo->detail);
        $this->assertStringContainsString('api/orders', (string) $bloqueo->detail);
    }

    /**
     * CA8: ni los eventos, ni los grants, ni el listado contienen un solo secreto.
     */
    public function test_ningun_evento_ni_listado_tiene_secretos()
    {
        $recorrido = $this->recorridoCompleto();
        $cred = $recorrido['cred'];

        $prohibidos = array_merge($recorrido['secretos'], [self::CUERPO_SECRETO, self::QUERY_SECRETA, self::CLAVE_ERRADA]);

        $filas = json_encode([
            'eventos' => DB::table(self::TABLA_EVENTOS)->get(),
            'grants'  => DB::table(self::TABLA_GRANTS)->get(),
        ]);
        $this->assertGreaterThan(200, strlen($filas), 'Hay auditoría que revisar (sino el test no prueba nada).');

        Artisan::call('comprador-prueba:listar');
        $listado = Artisan::output();
        Artisan::call('comprador-prueba:listar', ['--comercio' => $this->a['comercio']->id]);
        $listado_del_comercio = Artisan::output();

        // El listado sirve: muestra el comprador y el estado revocado.
        $this->assertStringContainsString($cred['email'], $listado_del_comercio);
        $this->assertStringContainsString('revocado', mb_strtolower($listado_del_comercio));

        foreach ($prohibidos as $secreto) {
            $this->assertStringNotContainsString($secreto, $filas, 'Una fila de auditoría o de grants trae un secreto.');
            $this->assertStringNotContainsString($secreto, $listado, 'El listado trae un secreto.');
            $this->assertStringNotContainsString($secreto, $listado_del_comercio, 'El listado del comercio trae un secreto.');
        }
    }
}
