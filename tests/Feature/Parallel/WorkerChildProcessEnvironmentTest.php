<?php

namespace Tests\Feature\Parallel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use RuntimeException;
use Tests\Fakes\EntornoSinCredenciales;
use Tests\Parallel\WorkerDatabase;
use Tests\TestCase;

/**
 * Regresión del aislamiento de los PROCESOS HIJOS (`proc_open` + bootstrap de Laravel) en la suite paralela.
 *
 * 🔴 POR QUÉ EXISTE (26/11/2026, postmerge de master 785b09f). `OrderEmailsTest::test_concurrente_claim_en_dos_procesos_y_huerfano_no_reintentable`
 * lanza dos intérpretes PHP con `getenv()` del test, y cada hijo arranca la aplicación y hace `Order::findOrFail($id)`. El ruteo por worker
 * (`WorkerDatabase::route_test_case()`) sólo cambiaba `config()`, que vive en la memoria del proceso del worker: el hijo releía su
 * entorno (`DB_DATABASE` = la titular) y se conectaba a la titular, no a `<titular>_test_<N>`, donde estaba el pedido. En serie pasaba
 * (la titular ES la base del test); con `--parallel` daba `ModelNotFoundException`. Un hijo que ESCRIBIERA en vez de leer habría ensuciado
 * la titular compartida por todos los workers.
 *
 * Cómo se simula un worker sin serlo (igual que `WorkerDatabaseIsolationTest`): `$_SERVER['LARAVEL_PARALLEL_TESTING']`,
 * `ParallelTesting::resolveTokenUsing()` y `ParallelTesting::callSetUpTestCaseCallbacks()`. Los tokens simulados (97, 98) no crean ni
 * abren ninguna base: el hijo sólo lee su configuración. Estos tests no usan `DatabaseTransactions` y no hacen DDL.
 *
 * Lo que fijan: (1) el hijo ve la base de SU worker, (2) nunca la titular ni la de otro worker, (3) no se filtra nada más que el nombre
 * de la base, (4) en serie y con `without_databases` no cambia nada, (5) restaurar no contamina a las aplicaciones siguientes.
 */
class WorkerChildProcessEnvironmentTest extends TestCase
{
    /**
     * Entorno propio del test (variables que se tocan) para devolverlas a cómo estaban en cualquier caso.
     *
     * @var array
     */
    private $saved_env = [];

    /**
     * Normaliza el entorno y guarda el estado de las variables que estos tests tocan, para devolverlo en `tearDown()`.
     *
     * 🔴 Dentro de un worker real el ruteo propio del test ya exportó la base del worker durante `parent::setUp()`. Se lo restaura acá
     * para partir siempre de lo mismo que en serie (la titular) y para que el estado interno del ruteo quede vacío: de otro modo los
     * tests que simulan un worker y restauran dejarían el entorno en un valor que el `tearDown` real ya no sabe deshacer.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        WorkerDatabase::restore_environment();

        foreach (['DB_DATABASE', 'DATABASE_URL'] as $name) {
            $this->saved_env[$name] = getenv($name);
        }
    }

    /**
     * Devuelve el entorno y los resolvedores al estado de antes del test, aunque haya fallado.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        // 🔴 Primero se vacía el estado interno del ruteo y recién después se devuelven las variables: `test_database_url_...` pone una
        // `DATABASE_URL` de mentira ANTES de simular, y el ruteo la guardaría como "original". Sin esto, el `createApplication()` del
        // test siguiente la restauraría y todos los tests de la corrida (en serie) se conectarían con un usuario que no existe.
        WorkerDatabase::restore_environment();

        foreach ($this->saved_env as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }

        ParallelTesting::resolveTokenUsing(null);
        ParallelTesting::resolveOptionsUsing(null);

        parent::tearDown();
    }

    /**
     * CA-H1: un hijo con bootstrap, lanzado con el entorno del test como hace `OrderEmailsTest`, queda conectado a la base de su worker.
     * Hoy queda en la titular.
     *
     * @return void
     */
    public function test_a_child_process_sees_the_database_of_its_worker()
    {
        $slot = $this->slot_database_of_this_run();

        $this->run_setup_callbacks('97', true, false);

        $child = $this->child_process_view();

        $this->assertSame($slot . '_test_97', $child['config']);
        $this->assertSame($slot . '_test_97', $child['env']);
    }

    /**
     * CA-H2: el hijo nunca ve la titular ni la base de otro worker: con dos workers simulados, uno detrás del otro, cada hijo ve la suya.
     *
     * @return void
     */
    public function test_a_child_process_never_sees_the_slot_or_another_workers_database()
    {
        $slot = $this->slot_database_of_this_run();

        $this->run_setup_callbacks('97', true, false);
        $first = $this->child_process_view();

        $this->run_setup_callbacks('98', true, false);
        $second = $this->child_process_view();

        $this->assertSame($slot . '_test_97', $first['config']);
        $this->assertSame($slot . '_test_98', $second['config']);
        $this->assertNotSame($slot, $first['config']);
        $this->assertNotSame($slot . '_test_97', $second['config']);
        $this->assertNotSame($slot, $second['config']);
    }

    /**
     * CA-H3: lo único que el ruteo agrega o cambia en el entorno es el nombre de la base. No entra ninguna credencial ni otra variable,
     * y las neutralizadas de `EntornoSinCredenciales` siguen como estaban.
     *
     * @return void
     */
    public function test_only_the_database_name_changes_in_the_environment()
    {
        $slot = $this->slot_database_of_this_run();
        $before = getenv();

        $this->run_setup_callbacks('97', true, false);

        $after = getenv();

        $changed = array_keys(array_merge(array_diff_assoc($after, $before), array_diff_assoc($before, $after)));
        sort($changed);

        $this->assertSame(['DB_DATABASE'], $changed, 'El ruteo sólo puede tocar DB_DATABASE (y DATABASE_URL si la conexión la usa).');
        $this->assertSame($slot . '_test_97', $after['DB_DATABASE']);
        $this->assertSame($before['DB_USERNAME'] ?? null, $after['DB_USERNAME'] ?? null);
        $this->assertSame($before['DB_PASSWORD'] ?? null, $after['DB_PASSWORD'] ?? null);
    }

    /**
     * CA-H4: si la conexión se arma con `DATABASE_URL`, la base va también en la URL del entorno del hijo y las credenciales de la URL
     * no cambian.
     *
     * @return void
     */
    public function test_database_url_of_the_child_carries_the_worker_database()
    {
        $slot = $this->slot_database_of_this_run();
        $key = $this->url_config_key();
        $original_url = config($key);

        try {
            $url = 'mysql://usuario_sintetico:clave_sintetica@127.0.0.1:33060/' . $slot;
            putenv('DATABASE_URL=' . $url);
            config([$key => $url]);

            $this->run_setup_callbacks('97', true, false);

            $this->assertSame(
                'mysql://usuario_sintetico:clave_sintetica@127.0.0.1:33060/' . $slot . '_test_97',
                getenv('DATABASE_URL')
            );
        } finally {
            config([$key => $original_url]);
            DB::purge();
        }
    }

    /**
     * CA-H5: cuando Laravel ya mandó la configuración a la base del worker (clases con `DatabaseTransactions`), igual se exporta al
     * entorno: el ruteo no puede cortar antes de llegar a los hijos.
     *
     * @return void
     */
    public function test_environment_is_exported_even_when_the_config_is_already_on_the_worker_database()
    {
        $slot = $this->slot_database_of_this_run();
        $key = $this->database_config_key();
        $original = config($key);

        try {
            config([$key => $slot . '_test_97']);

            $this->run_setup_callbacks('97', true, false);

            $this->assertSame($slot . '_test_97', $this->child_process_view()['config']);
        } finally {
            config([$key => $original]);
            DB::purge();
        }
    }

    /**
     * CA-H6 (no regresión): en serie, y con `without_databases`, el hijo sigue viendo la base que ya tenía (la titular en serie). Nada
     * se exporta.
     *
     * @return void
     */
    public function test_serial_run_and_without_databases_keep_the_slot_for_children()
    {
        // Lo que se exige es que la simulación de serie / without_databases no cambie NADA respecto de lo que había.
        $slot = (string) getenv('DB_DATABASE');
        $before = getenv();

        $this->run_setup_callbacks('97', false, false);
        $serial = $this->child_process_view();
        $after_serial = getenv();

        $this->run_setup_callbacks('97', true, true);
        $without_databases = $this->child_process_view();
        $after_without_databases = getenv();

        $this->assertSame($slot, $serial['config']);
        $this->assertSame($slot, $without_databases['config']);
        $this->assertSame($before, $after_serial);
        $this->assertSame($before, $after_without_databases);
    }

    /**
     * CA-H7: sobre una base que no es titular de slot el ruteo corta y NO exporta nada al entorno (ningún hijo puede apuntar a otra base).
     *
     * @return void
     */
    public function test_a_non_slot_database_stops_before_touching_the_environment()
    {
        $key = $this->database_config_key();
        $original = config($key);
        $before = getenv();
        $thrown = null;

        try {
            config([$key => 'tienda']);

            try {
                $this->run_setup_callbacks('97', true, false);
            } catch (RuntimeException $exception) {
                $thrown = $exception;
            }
        } finally {
            config([$key => $original]);
            DB::purge();
        }

        $this->assertNotNull($thrown, 'El ruteo tendría que cortar con RuntimeException sobre una base que no es de slot.');
        $this->assertSame($before, getenv());
    }

    /**
     * CA-H8: el `tearDown` del test (callbacks de Laravel) devuelve el entorno a la titular. El hijo de un test siguiente vuelve a ver la
     * titular y no la base del test anterior.
     *
     * @return void
     */
    public function test_teardown_restores_the_environment_for_the_next_children()
    {
        $slot = $this->slot_database_of_this_run();

        $this->run_setup_callbacks('97', true, false);
        $this->assertSame($slot . '_test_97', getenv('DB_DATABASE'), 'Primero tiene que estar exportada la base del worker.');

        $this->run_teardown_callbacks('97');

        $this->assertSame($slot, getenv('DB_DATABASE'));
        $this->assertSame($slot, $this->child_process_view()['config']);
    }

    /**
     * CA-H9: aunque el `tearDown` no haya corrido (test que revienta, simulación en serie), la aplicación siguiente arranca sin la base
     * del test anterior: el entorno vuelve a la titular al crear la aplicación y su configuración también.
     *
     * @return void
     */
    public function test_a_new_application_does_not_inherit_the_previous_workers_environment()
    {
        $slot = $this->slot_database_of_this_run();

        $this->run_setup_callbacks('97', true, false);
        $this->assertSame($slot . '_test_97', getenv('DB_DATABASE'), 'Primero tiene que estar exportada la base del worker.');

        $next = $this->createApplication();

        try {
            $this->assertSame($slot, getenv('DB_DATABASE'));
            $this->assertSame($slot, $next['config']->get($this->database_config_key()));
            $this->assertSame($slot, $this->child_process_view()['config']);
        } finally {
            // La aplicación nueva se apropió de los globales de Laravel al arrancar: se le devuelven a la del test antes de seguir.
            \Illuminate\Container\Container::setInstance($this->app);
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
            \Illuminate\Support\Facades\Facade::setFacadeApplication($this->app);
            $next->flush();
        }
    }

    /**
     * CA-H10: restaurar es incondicional. Si entre el ruteo y el `tearDown` alguien dejó otro valor en `DB_DATABASE` (el de su propio
     * worker, por ejemplo), igual se vuelve al original: de lo contrario el test siguiente del mismo worker lo tomaría como "original".
     *
     * @return void
     */
    public function test_restore_returns_to_the_original_even_if_the_variable_was_changed_in_between()
    {
        $slot = $this->slot_database_of_this_run();

        putenv('DB_DATABASE=' . $slot);
        $this->run_setup_callbacks('97', true, false);
        $this->assertSame($slot . '_test_97', getenv('DB_DATABASE'), 'Primero tiene que estar exportada la base del worker.');

        putenv('DB_DATABASE=' . $slot . '_test_5');
        $this->run_teardown_callbacks('97');

        $this->assertSame($slot, getenv('DB_DATABASE'));
        $this->assertSame($slot, $this->child_process_view()['config']);
    }

    /**
     * Lanza un hijo como lo hace `OrderEmailsTest` (`proc_open` con el entorno del test más las credenciales de mentira), arranca la
     * aplicación y devuelve la base que ve por configuración y por entorno. No abre ninguna conexión.
     *
     * @return array{config: string, env: string}
     */
    private function child_process_view(): array
    {
        $code = 'require "vendor/autoload.php"; $app=require "bootstrap/app.php";'
            . '$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();'
            . '$default=config("database.default");'
            . 'echo json_encode(["config"=>config("database.connections.".$default.".database"),"env"=>getenv("DB_DATABASE")]);';
        $child_env = array_merge(getenv(), EntornoSinCredenciales::para_procesos_hijos());

        $this->assertTrue(function_exists('proc_open'), 'Se requiere runner con procesos reales');

        $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $child_env);
        $this->assertIsResource($process);

        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $output . $errors);

        $view = json_decode($output, true);
        $this->assertIsArray($view, 'El hijo no devolvió JSON: ' . $output . $errors);

        return $view;
    }

    /**
     * Titular de slot de esta corrida: la base configurada sin el sufijo `_test_<N>` que ya le haya puesto un worker real.
     *
     * @return string
     */
    private function slot_database_of_this_run(): string
    {
        return preg_replace('/_test_[0-9]+$/', '', (string) config($this->database_config_key()));
    }

    /**
     * Clave de configuración de la base de la conexión por defecto.
     *
     * @return string
     */
    private function database_config_key(): string
    {
        return 'database.connections.' . config('database.default') . '.database';
    }

    /**
     * Clave de configuración de la URL de la conexión por defecto.
     *
     * @return string
     */
    private function url_config_key(): string
    {
        return 'database.connections.' . config('database.default') . '.url';
    }

    /**
     * Simula el arranque de un test sin trait de base en un worker (o en serie, o con `without_databases`): llama a los callbacks de
     * `setUp` que Laravel guarda en la aplicación. Restaura `$_SERVER` al terminar; el entorno lo devuelve `tearDown()`.
     *
     * @param string $token Token del worker simulado.
     * @param bool $parallel Si se simula `LARAVEL_PARALLEL_TESTING`.
     * @param bool $without_databases Si se simula la opción `without_databases`.
     *
     * @return void
     */
    private function run_setup_callbacks(string $token, bool $parallel, bool $without_databases): void
    {
        $this->with_simulated_worker($token, $parallel, $without_databases, function () {
            ParallelTesting::callSetUpTestCaseCallbacks(new class {
            });
        });
    }

    /**
     * Simula el final de un test del worker: llama a los callbacks de `tearDown` que Laravel guarda en la aplicación.
     *
     * @param string $token Token del worker simulado.
     *
     * @return void
     */
    private function run_teardown_callbacks(string $token): void
    {
        $this->with_simulated_worker($token, true, false, function () {
            ParallelTesting::callTearDownTestCaseCallbacks(new class {
            });
        });
    }

    /**
     * Ejecuta algo con el worker simulado y deja `$_SERVER` como estaba.
     *
     * @param string $token Token del worker simulado.
     * @param bool $parallel Si se simula `LARAVEL_PARALLEL_TESTING`.
     * @param bool $without_databases Si se simula la opción `without_databases`.
     * @param callable $callback Lo que se ejecuta con la simulación puesta.
     *
     * @return void
     */
    private function with_simulated_worker(string $token, bool $parallel, bool $without_databases, callable $callback): void
    {
        $had_flag = array_key_exists('LARAVEL_PARALLEL_TESTING', $_SERVER);
        $old_flag = $had_flag ? $_SERVER['LARAVEL_PARALLEL_TESTING'] : null;

        try {
            if ($parallel) {
                $_SERVER['LARAVEL_PARALLEL_TESTING'] = '1';
            } else {
                unset($_SERVER['LARAVEL_PARALLEL_TESTING']);
            }

            ParallelTesting::resolveTokenUsing(function () use ($token) {
                return $token;
            });
            ParallelTesting::resolveOptionsUsing(function ($option) use ($without_databases) {
                return $without_databases && $option === 'without_databases';
            });

            $callback();
        } finally {
            if ($had_flag) {
                $_SERVER['LARAVEL_PARALLEL_TESTING'] = $old_flag;
            } else {
                unset($_SERVER['LARAVEL_PARALLEL_TESTING']);
            }
        }
    }
}
