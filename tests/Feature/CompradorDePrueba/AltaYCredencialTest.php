<?php

namespace Tests\Feature\CompradorDePrueba;

use App\Buyer;
use App\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * CA2 y CA9 — Alta con autorización explícita, credencial fuera de pantalla y fixtures sólo de prueba.
 *
 * `comprador-prueba:crear` tiene que dejar el comprador sintético, la autorización (con quién la dio
 * y para qué) y el archivo 0600 con la clave, SIN mostrar la clave por pantalla; y tiene que negarse
 * (código 1 y cero filas nuevas) ante cualquier dato que debilite la autorización o la custodia de la
 * credencial.
 */
class AltaYCredencialTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCompradorDePrueba;

    /** @var array  tienda A (comercio, categoría, artículos) */
    private $a;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararCompradorDePrueba();
        $this->a = $this->armarTienda('A');
    }

    protected function tearDown(): void
    {
        $this->limpiarCompradorDePrueba();

        parent::tearDown();
    }

    /**
     * CA2: un comando, un buyer, un grant, un archivo 0600 que vale, y la clave nunca por pantalla.
     */
    public function test_crea_comprador_grant_y_archivo_0600_sin_mostrar_clave()
    {
        $archivo = $this->directorio_salida.'/a.json';
        $buyers_antes = Buyer::where('user_id', $this->a['comercio']->id)->count();
        $grants_antes = $this->filasDe(self::TABLA_GRANTS);

        $codigo = Artisan::call('comprador-prueba:crear', [
            '--comercio'       => $this->a['comercio']->id,
            '--autorizado-por' => 'lucas@test',
            '--motivo'         => 'verificar el ecommerce desde Dotin',
            '--dias'           => 7,
            '--salida'         => $archivo,
        ]);
        $salida = Artisan::output();

        $this->assertSame(0, $codigo, 'El alta con datos válidos sale con código 0. Salida: '.$salida);

        // Un buyer nuevo, del comercio A, con el dominio reservado.
        $this->assertSame($buyers_antes + 1, Buyer::where('user_id', $this->a['comercio']->id)->count());
        $credencial = json_decode(file_get_contents($archivo), true);
        $buyer = Buyer::where('email', $credencial['email'])->first();
        $this->assertNotNull($buyer, 'El buyer del archivo existe.');
        $this->assertSame((int) $this->a['comercio']->id, (int) $buyer->user_id);
        $this->assertStringEndsWith(self::DOMINIO_DE_PRUEBA, $buyer->email);

        // Un grant nuevo: del comercio A, de ese buyer, quién lo autorizó, y a 7 días (±1 min).
        $this->assertSame($grants_antes + 1, $this->filasDe(self::TABLA_GRANTS));
        $grant = $this->grant($credencial['grant_id']);
        $this->assertNotNull($grant);
        $this->assertSame((int) $this->a['comercio']->id, (int) $grant->owner_id);
        $this->assertSame((int) $buyer->id, (int) $grant->buyer_id);
        $this->assertSame('lucas@test', $grant->authorized_by);
        $this->assertSame('verificar el ecommerce desde Dotin', $grant->reason);
        $this->assertNull($grant->revoked_at);
        $esperado = Carbon::now()->addDays(7);
        $this->assertLessThanOrEqual(60, abs($esperado->diffInSeconds(Carbon::parse($grant->expires_at), false)),
            'El vencimiento es ahora + 7 días (±1 minuto).');

        // El archivo: permisos 0600 y una clave que valida contra el hash del buyer.
        clearstatcache(true, $archivo);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($archivo)), -4), 'El archivo de credencial es 0600.');
        $this->assertTrue(Hash::check($credencial['password'], $buyer->password), 'La clave del archivo valida contra el buyer.');
        $this->assertGreaterThanOrEqual(32, strlen($credencial['password']), 'La clave es larga y aleatoria.');

        // La pantalla: lo permitido sí, la clave nunca.
        $this->assertStringNotContainsString($credencial['password'], $salida, 'La salida del comando NO trae la clave.');
        $this->assertStringContainsString($credencial['email'], $salida);
        $this->assertStringContainsString($archivo, $salida);

        // La auditoría del alta.
        $autorizados = $this->eventos('autorizado', $this->a['comercio']->id);
        $this->assertCount(1, $autorizados, 'Un evento `autorizado`.');
        $this->assertSame((int) $credencial['grant_id'], (int) $autorizados[0]->grant_id);
    }

    /**
     * CA2: sin quién autoriza o sin motivo no hay alta.
     */
    public function test_rechaza_sin_autorizacion_o_motivo()
    {
        $casos = [
            'sin --autorizado-por' => ['--motivo' => 'un motivo'],
            'sin --motivo'         => ['--autorizado-por' => 'lucas@test'],
        ];

        foreach ($casos as $descripcion => $parciales) {
            $archivo = $this->directorio_salida.'/'.md5($descripcion).'.json';
            $buyers = $this->filasDe('buyers');
            $grants = $this->filasDe(self::TABLA_GRANTS);

            $codigo = Artisan::call('comprador-prueba:crear', array_merge([
                '--comercio' => $this->a['comercio']->id,
                '--dias'     => 7,
                '--salida'   => $archivo,
            ], $parciales));

            $this->assertSame(1, $codigo, $descripcion.': tiene que salir con código 1.');
            $this->assertSame($buyers, $this->filasDe('buyers'), $descripcion.': 0 buyers nuevos.');
            $this->assertSame($grants, $this->filasDe(self::TABLA_GRANTS), $descripcion.': 0 grants nuevos.');
            $this->assertFileDoesNotExist($archivo, $descripcion.': no se escribe la credencial.');
        }
    }

    /**
     * CA2: el máximo es 30 días (y el mínimo 1).
     */
    public function test_rechaza_mas_de_30_dias()
    {
        foreach ([31, 365, 0] as $dias) {
            $archivo = $this->directorio_salida.'/dias-'.$dias.'.json';
            $buyers = $this->filasDe('buyers');
            $grants = $this->filasDe(self::TABLA_GRANTS);

            $codigo = Artisan::call('comprador-prueba:crear', [
                '--comercio'       => $this->a['comercio']->id,
                '--autorizado-por' => 'lucas@test',
                '--motivo'         => 'un motivo',
                '--dias'           => $dias,
                '--salida'         => $archivo,
            ]);

            $this->assertSame(1, $codigo, '--dias='.$dias.' fuera de 1..30 sale con código 1.');
            $this->assertSame($buyers, $this->filasDe('buyers'), '--dias='.$dias.': 0 buyers nuevos.');
            $this->assertSame($grants, $this->filasDe(self::TABLA_GRANTS), '--dias='.$dias.': 0 grants nuevos.');
            $this->assertFileDoesNotExist($archivo);
        }

        // Control: 30 es el último día válido.
        $valido = $this->crearCompradorDePrueba($this->a['comercio'], ['dias' => 30]);
        $this->assertNotNull($valido['buyer'], '--dias=30 sí se acepta.');
    }

    /**
     * CA2: el comercio tiene que existir y ser dueño (no un empleado).
     */
    public function test_rechaza_comercio_inexistente_o_empleado()
    {
        $empleado = User::create([
            'name'     => 'Empleado Test',
            'email'    => 'cp-empleado-'.uniqid().'@test.local',
            'password' => bcrypt('secreto'),
            'owner_id' => $this->a['comercio']->id,
        ]);

        $casos = ['inexistente' => 987654321, 'empleado (owner_id no nulo)' => $empleado->id];

        foreach ($casos as $descripcion => $comercio_id) {
            $archivo = $this->directorio_salida.'/'.md5($descripcion).'.json';
            $buyers = $this->filasDe('buyers');
            $grants = $this->filasDe(self::TABLA_GRANTS);

            $codigo = Artisan::call('comprador-prueba:crear', [
                '--comercio'       => $comercio_id,
                '--autorizado-por' => 'lucas@test',
                '--motivo'         => 'un motivo',
                '--dias'           => 7,
                '--salida'         => $archivo,
            ]);

            $this->assertSame(1, $codigo, 'Comercio '.$descripcion.': código 1.');
            $this->assertSame($buyers, $this->filasDe('buyers'), 'Comercio '.$descripcion.': 0 buyers nuevos.');
            $this->assertSame($grants, $this->filasDe(self::TABLA_GRANTS), 'Comercio '.$descripcion.': 0 grants nuevos.');
            $this->assertFileDoesNotExist($archivo);
        }
    }

    /**
     * CA2: la credencial sólo se escribe en una ruta absoluta, fuera del repo y que no exista.
     */
    public function test_rechaza_salida_relativa_dentro_del_repo_o_existente()
    {
        $existente = $this->directorio_salida.'/ya-existe.json';
        file_put_contents($existente, 'contenido previo');

        $dentro_del_repo = base_path('storage/framework/testing/comprador-prueba-'.uniqid().'.json');

        $casos = [
            'relativa'          => 'credencial-relativa-'.uniqid().'.json',
            'dentro de base_path' => $dentro_del_repo,
            'ya existente'      => $existente,
        ];

        foreach ($casos as $descripcion => $salida) {
            $buyers = $this->filasDe('buyers');
            $grants = $this->filasDe(self::TABLA_GRANTS);

            $codigo = Artisan::call('comprador-prueba:crear', [
                '--comercio'       => $this->a['comercio']->id,
                '--autorizado-por' => 'lucas@test',
                '--motivo'         => 'un motivo',
                '--dias'           => 7,
                '--salida'         => $salida,
            ]);

            $this->assertSame(1, $codigo, '--salida '.$descripcion.': código 1.');
            $this->assertSame($buyers, $this->filasDe('buyers'), '--salida '.$descripcion.': 0 buyers nuevos.');
            $this->assertSame($grants, $this->filasDe(self::TABLA_GRANTS), '--salida '.$descripcion.': 0 grants nuevos.');
        }

        $this->assertSame('contenido previo', file_get_contents($existente), 'No pisa un archivo existente.');
        $this->assertFileDoesNotExist($dentro_del_repo, 'No escribe dentro del repo.');
        $this->assertFileDoesNotExist(base_path($casos['relativa']), 'No escribe una ruta relativa en el cwd/repo.');
    }

    /**
     * CA9: las fixtures locales sólo corren en entorno de prueba y con una base de prueba.
     */
    public function test_fixtures_solo_en_entorno_de_prueba()
    {
        $comercios = User::where('status', 'commerce')->count();
        $articulos = DB::table('articles')->count();

        // En `testing` y con una base `*test*` (tienda_testing_*): dos comercios y cuatro artículos.
        $codigo = Artisan::call('comprador-prueba:fixtures-locales');
        $salida = Artisan::output();

        $this->assertSame(0, $codigo, 'En testing con base de prueba sale con código 0. Salida: '.$salida);
        $this->assertSame($comercios + 2, User::where('status', 'commerce')->count(), 'Crea dos comercios.');
        $this->assertSame($articulos + 4, DB::table('articles')->count(), 'Crea cuatro artículos.');
        $this->assertSame(2, DB::table('articles')->where('name', 'Artículo disponible de prueba')->where('stock', 5)
            ->where('online', 1)->whereIn('user_id', DB::table('users')->where('status', 'commerce')->pluck('id'))
            ->whereIn('id', DB::table('articles')->orderByDesc('id')->limit(4)->pluck('id'))->count(),
            'Dos «disponible» con stock 5 (uno por comercio).');
        $this->assertSame(2, DB::table('articles')->where('name', 'Artículo agotado de prueba')->where('stock', 0)
            ->whereIn('id', DB::table('articles')->orderByDesc('id')->limit(4)->pluck('id'))->count(),
            'Dos «agotado» con stock 0 (uno por comercio).');

        // La salida es un JSON que menciona los ids creados.
        $json = json_decode($salida, true);
        $this->assertIsArray($json, 'La salida es un JSON: '.$salida);
        $valores = [];
        array_walk_recursive($json, function ($valor) use (&$valores) {
            $valores[] = (string) $valor;
        });
        foreach (DB::table('articles')->orderByDesc('id')->limit(4)->pluck('id') as $id) {
            $this->assertContains((string) $id, $valores, 'El JSON trae el id del artículo '.$id.'.');
        }

        // Con APP_ENV=production (forzado): código 1 y nada nuevo.
        $entorno_original = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $comercios = User::where('status', 'commerce')->count();
            $articulos = DB::table('articles')->count();

            $codigo = Artisan::call('comprador-prueba:fixtures-locales');

            $this->assertSame(1, $codigo, 'En producción las fixtures se niegan con código 1.');
            $this->assertSame($comercios, User::where('status', 'commerce')->count(), 'En producción: 0 comercios nuevos.');
            $this->assertSame($articulos, DB::table('articles')->count(), 'En producción: 0 artículos nuevos.');
        } finally {
            $this->app['env'] = $entorno_original;
        }
    }
}
