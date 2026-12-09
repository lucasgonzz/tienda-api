<?php

namespace Tests\Unit\Parallel;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Parallel\WorkerDatabase;

/**
 * Tests de aceptación (CA2, CA3, CA4, CA5 y CA6) de las reglas puras del aislamiento paralelo de la suite.
 *
 * 🔴 Son funciones puras: no abren la aplicación ni la base. Por eso esta clase extiende `PHPUnit\Framework\TestCase` y corre
 * igual en serie que dentro de un worker de ParaTest. Lo que necesita base real (el clon de tablas, el ruteo de un test sin
 * trait) está en `Tests\Feature\Parallel\WorkerDatabaseIsolationTest`.
 *
 * La clase `Tests\Parallel\WorkerDatabase` es la que concentra las reglas: el nombre de la base de cada worker, qué bases se
 * aceptan como titular, cuántos workers se permiten, cuándo la extensión de PHPUnit debe actuar y qué bases acepta un
 * subproceso. Cada regla está acá fijada con sus casos límite para que una lista manual de excepciones no vuelva a hacer falta.
 */
class SuiteIsolationTest extends TestCase
{
    /**
     * CA2: el nombre de la base de un worker es la titular de slot más `_test_<token>`.
     *
     * @return void
     */
    public function test_builds_the_worker_database_name()
    {
        $this->assertSame('tienda_testing_s45_test_3', WorkerDatabase::worker_database_name('tienda_testing_s45', 3));
        $this->assertSame('tienda_testing_s45_test_3', WorkerDatabase::worker_database_name('tienda_testing_s45', '3'));
        $this->assertSame('tienda_testing_s7_test_12', WorkerDatabase::worker_database_name('tienda_testing_s7', 12));
    }

    /**
     * CA2: un token que no es un entero positivo no construye ningún nombre (nunca se arma `_test_0` ni `_test_x`).
     *
     * @dataProvider invalid_tokens
     *
     * @param mixed $token Token inválido.
     *
     * @return void
     */
    public function test_rejects_tokens_that_are_not_a_positive_integer($token)
    {
        $this->expectException(RuntimeException::class);

        WorkerDatabase::worker_database_name('tienda_testing_s45', $token);
    }

    /**
     * Tokens que no pueden formar el nombre de una base de worker.
     *
     * @return array
     */
    public static function invalid_tokens(): array
    {
        return [
            'cero' => [0],
            'cero como texto' => ['0'],
            'negativo' => [-1],
            'letra' => ['x'],
            'vacio' => [''],
            'con cero a la izquierda' => ['01'],
            'con sufijo de SQL' => ['1; DROP DATABASE x'],
        ];
    }

    /**
     * CA2: una titular de slot (`tienda_testing_s<N>`) se acepta sin lanzar nada.
     *
     * @return void
     */
    public function test_accepts_a_testing_slot_database()
    {
        WorkerDatabase::assert_slot_database('tienda_testing_s45');
        WorkerDatabase::assert_slot_database('tienda_testing_s1');

        $this->assertTrue(true);
    }

    /**
     * CA2: sólo una titular de slot se acepta. Producción, una base ajena, una titular incompleta, una con basura al final y una
     * base de worker (ya con sufijo) se rechazan: el paralelo nunca corre ni clona sobre ellas.
     *
     * @dataProvider databases_that_are_not_a_slot
     *
     * @param string $name Nombre de base que no es una titular de slot.
     *
     * @return void
     */
    public function test_rejects_databases_that_are_not_a_testing_slot(string $name)
    {
        $this->expectException(RuntimeException::class);

        WorkerDatabase::assert_slot_database($name);
    }

    /**
     * Los seis valores de CA2.
     *
     * @return array
     */
    public static function databases_that_are_not_a_slot(): array
    {
        return [
            'la base de la tienda' => ['tienda'],
            'una base real de hosting' => ['u767360347_ferretotal'],
            'slot sin numero' => ['tienda_testing_s'],
            'slot con basura al final' => ['tienda_testing_s45x'],
            'base de worker, no titular' => ['tienda_testing_s45_test_1'],
            'vacia' => [''],
        ];
    }

    /**
     * CA3: fuera de un worker de ParaTest la extensión no hace nada. Se prueba la regla pura que decide si actúa, porque llamar a
     * `bootstrap()` dentro de un worker real volvería a clonar la base que el propio test está usando.
     *
     * La extensión actúa sólo si hay `LARAVEL_PARALLEL_TESTING`, hay token, el proceso es un worker de ParaTest y nadie pidió
     * `without_databases`. Con una sola condición que falte (proceso principal de ParaTest, un `phpunit` hijo que hereda el token,
     * serie) queda inerte.
     *
     * @dataProvider worker_conditions
     *
     * @param array $server Valores de `$_SERVER`.
     * @param bool $inside_worker Si el proceso es un worker de ParaTest.
     * @param bool $expected Si la extensión debe actuar.
     *
     * @return void
     */
    public function test_extension_is_inert_outside_a_paratest_worker(array $server, bool $inside_worker, bool $expected)
    {
        $this->assertSame($expected, WorkerDatabase::must_prepare($server, $inside_worker));
    }

    /**
     * Combinaciones de las tres condiciones más `without_databases`.
     *
     * @return array
     */
    public static function worker_conditions(): array
    {
        $parallel = ['LARAVEL_PARALLEL_TESTING' => '1', 'TEST_TOKEN' => '3'];

        return [
            'worker de ParaTest con token' => [$parallel, true, true],
            'proceso principal de ParaTest o phpunit hijo' => [$parallel, false, false],
            'serie, sin variables' => [[], false, false],
            'serie dentro de la clase de worker' => [[], true, false],
            'sin LARAVEL_PARALLEL_TESTING' => [['TEST_TOKEN' => '3'], true, false],
            'con LARAVEL_PARALLEL_TESTING vacia' => [['LARAVEL_PARALLEL_TESTING' => '', 'TEST_TOKEN' => '3'], true, false],
            'sin token' => [['LARAVEL_PARALLEL_TESTING' => '1'], true, false],
            'token cero' => [['LARAVEL_PARALLEL_TESTING' => '1', 'TEST_TOKEN' => '0'], true, false],
            'token vacio' => [['LARAVEL_PARALLEL_TESTING' => '1', 'TEST_TOKEN' => ''], true, false],
            'sin bases por pedido de la corrida' => [$parallel + ['LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES' => '1'], true, false],
        ];
    }

    /**
     * CA4: la guarda de un subproceso sin token (serie) acepta sólo una titular de slot, y rechaza una base de worker.
     * Con token T acepta sólo exactamente `<titular>_test_T`: ni otro worker, ni la titular sin sufijo, ni la base de la tienda.
     *
     * @dataProvider subprocess_cases
     *
     * @param string $database Base que le pasa el test al subproceso.
     * @param string|null $token Token del worker (`TEST_TOKEN`) o null en serie.
     * @param bool $expected Si el subproceso debe aceptarla.
     *
     * @return void
     */
    public function test_subprocess_accepts_only_the_slot_or_its_own_worker_database(string $database, ?string $token, bool $expected)
    {
        $this->assertSame($expected, WorkerDatabase::is_allowed_in_subprocess($database, $token));
    }

    /**
     * Casos de CA4 (serie y token 3).
     *
     * @return array
     */
    public static function subprocess_cases(): array
    {
        return [
            'serie: la titular' => ['tienda_testing_s45', null, true],
            'serie: base de worker' => ['tienda_testing_s45_test_3', null, false],
            'serie: la tienda' => ['tienda', null, false],
            'serie: vacia' => ['', null, false],
            'token 3: su propia base' => ['tienda_testing_s45_test_3', '3', true],
            'token 3: la base de otro worker' => ['tienda_testing_s45_test_4', '3', false],
            'token 3: la titular sin sufijo' => ['tienda_testing_s45', '3', false],
            'token 3: la tienda' => ['tienda', '3', false],
            'token 3: slot con basura' => ['tienda_testing_s45x_test_3', '3', false],
            'token 3: sufijo con cero a la izquierda' => ['tienda_testing_s45_test_03', '3', false],
        ];
    }

    /**
     * CA5: `phpunit.xml` fuerza caché y sesión en `array`, tanto como `<server>` como `<env force="true">`. Sin eso, un `--env=testing`
     * o una variable exportada hace que los workers compartan el limitador de pedidos en disco (medido: ~400 respuestas 429).
     *
     * @return void
     */
    public function test_phpunit_xml_forces_array_cache_and_session()
    {
        $xpath = $this->phpunit_xml();

        foreach (['CACHE_DRIVER', 'SESSION_DRIVER'] as $variable) {
            $this->assertSame(
                1,
                $xpath->query("//php/server[@name='{$variable}' and @value='array']")->length,
                "phpunit.xml tiene que declarar <server name=\"{$variable}\" value=\"array\"/>."
            );
            $this->assertSame(
                1,
                $xpath->query("//php/env[@name='{$variable}' and @value='array' and @force='true']")->length,
                "phpunit.xml tiene que declarar <env name=\"{$variable}\" value=\"array\" force=\"true\"/>."
            );
        }
    }

    /**
     * CA1/CA3: `phpunit.xml` registra la extensión que prepara la base de cada worker. Sin ese registro el clon nunca corre.
     *
     * @return void
     */
    public function test_phpunit_xml_registers_the_worker_database_extension()
    {
        $this->assertSame(
            1,
            $this->phpunit_xml()->query("//extensions/bootstrap[@class='Tests\\Parallel\\WorkerDatabase']")->length
        );
    }

    /**
     * CA6: el máximo de workers es 6 si la variable falta o no es un entero positivo, y el valor pedido si lo es. Nunca ilimitado.
     *
     * @dataProvider max_workers_values
     *
     * @param string|null $raw Valor crudo de `TEST_PARALLEL_MAX_WORKERS`.
     * @param int $expected Máximo esperado.
     *
     * @return void
     */
    public function test_max_workers_defaults_to_six_and_is_never_unbounded(?string $raw, int $expected)
    {
        $this->assertSame($expected, WorkerDatabase::parse_max_workers($raw));
    }

    /**
     * Valores de CA6.
     *
     * @return array
     */
    public static function max_workers_values(): array
    {
        return [
            'sin variable' => [null, 6],
            'vacia' => ['', 6],
            'cero' => ['0', 6],
            'negativo' => ['-3', 6],
            'texto' => ['abc', 6],
            'decimal' => ['6.5', 6],
            'ocho' => ['8', 8],
            'uno' => ['1', 1],
            'doce' => ['12', 12],
        ];
    }

    /**
     * CA6: `max_workers()` lee `TEST_PARALLEL_MAX_WORKERS` del entorno del proceso (que `cc-php` ya reenvía) y devuelve 6 sin ella.
     * Restaura el entorno al terminar, porque dentro de un worker la variable puede estar exportada de verdad.
     *
     * @return void
     */
    public function test_max_workers_reads_the_environment_variable()
    {
        $had_server = array_key_exists('TEST_PARALLEL_MAX_WORKERS', $_SERVER);
        $old_server = $had_server ? $_SERVER['TEST_PARALLEL_MAX_WORKERS'] : null;
        $old_env = getenv('TEST_PARALLEL_MAX_WORKERS');

        try {
            unset($_SERVER['TEST_PARALLEL_MAX_WORKERS']);
            putenv('TEST_PARALLEL_MAX_WORKERS');
            $this->assertSame(6, WorkerDatabase::max_workers());

            $_SERVER['TEST_PARALLEL_MAX_WORKERS'] = '8';
            putenv('TEST_PARALLEL_MAX_WORKERS=8');
            $this->assertSame(8, WorkerDatabase::max_workers());
        } finally {
            if ($had_server) {
                $_SERVER['TEST_PARALLEL_MAX_WORKERS'] = $old_server;
            } else {
                unset($_SERVER['TEST_PARALLEL_MAX_WORKERS']);
            }
            putenv($old_env === false ? 'TEST_PARALLEL_MAX_WORKERS' : 'TEST_PARALLEL_MAX_WORKERS=' . $old_env);
        }
    }

    /**
     * CA6: un worker con token mayor al máximo se rechaza con el mensaje que dice qué hacer; con token igual al máximo, no.
     *
     * @return void
     */
    public function test_token_above_max_is_rejected()
    {
        WorkerDatabase::assert_token(6, 6);
        WorkerDatabase::assert_token('1', 6);

        try {
            WorkerDatabase::assert_token(7, 6);
            $this->fail('El worker 7 tendría que rechazarse con un máximo de 6.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                '--processes=7 supera el máximo de 6 workers de tienda-api; bajá --processes o exportá TEST_PARALLEL_MAX_WORKERS',
                $exception->getMessage()
            );
        }
    }

    /**
     * CA6: un token que no es un entero positivo tampoco pasa la guarda del máximo.
     *
     * @return void
     */
    public function test_token_that_is_not_a_positive_integer_is_rejected_by_the_max_guard()
    {
        $this->expectException(RuntimeException::class);

        WorkerDatabase::assert_token(0, 6);
    }

    /**
     * Abre `phpunit.xml` de la raíz del proyecto para consultarlo con XPath (sin ejecutar nada).
     *
     * @return DOMXPath
     */
    private function phpunit_xml(): DOMXPath
    {
        $document = new DOMDocument();
        $document->load(dirname(__DIR__, 3) . '/phpunit.xml');

        return new DOMXPath($document);
    }
}
