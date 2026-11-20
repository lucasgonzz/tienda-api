<?php

namespace Tests\Feature\Parallel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use RuntimeException;
use Tests\Parallel\WorkerDatabase;
use Tests\TestCase;

/**
 * Tests de aceptación (CA1, CA2 y CA3) del aislamiento paralelo con base real.
 *
 * 🔴 Esta clase NO usa `DatabaseTransactions` a propósito: `prepare()` hace DDL (CREATE/DROP DATABASE y CREATE TABLE), y en MariaDB
 * el DDL hace commit implícito. Además la clase tiene que ser justamente de las que Laravel NO rutea a la base del worker por sí
 * sola: es el caso que esta misión arregla.
 *
 * Cómo se simula un worker sin serlo: con la API pública de Laravel (`$_SERVER['LARAVEL_PARALLEL_TESTING']`,
 * `ParallelTesting::resolveTokenUsing()`, `ParallelTesting::callSetUpTestCaseCallbacks()`). El ruteo sólo cambia la configuración
 * (`database.connections.<default>.database`): no abre ninguna conexión nueva, así que el token simulado (97, 98) nunca crea ni toca
 * una base. Todo se restaura en `finally`, porque estos mismos tests corren también dentro de un worker real.
 */
class WorkerDatabaseIsolationTest extends TestCase
{
    /**
     * CA1: un test sin trait de base, en paralelo, queda conectado a `<titular>_test_<token>`. Hoy queda en la titular, compartida
     * por todos los workers.
     *
     * @return void
     */
    public function test_a_test_without_database_trait_uses_its_worker_database()
    {
        $slot = $this->slot_database_of_this_run();

        $database = $this->database_after_setup_callbacks('97');

        $this->assertSame($slot . '_test_97', $database);
    }

    /**
     * CA1: dos tokens distintos nunca comparten base.
     *
     * @return void
     */
    public function test_two_tokens_never_share_a_database()
    {
        $slot = $this->slot_database_of_this_run();

        $first = $this->database_after_setup_callbacks('97');
        $second = $this->database_after_setup_callbacks('98');

        $this->assertSame($slot . '_test_97', $first);
        $this->assertSame($slot . '_test_98', $second);
        $this->assertNotSame($first, $second);
    }

    /**
     * CA1 (no regresión): en serie (sin `LARAVEL_PARALLEL_TESTING`) la base no cambia.
     *
     * @return void
     */
    public function test_serial_run_keeps_the_slot_database()
    {
        $before = $this->current_database_config();

        $after = $this->database_after_setup_callbacks('97', false);

        $this->assertSame($before, $after);
    }

    /**
     * CA1 (no regresión): con la opción `without_databases` de Laravel la base no cambia, aunque haya token.
     *
     * @return void
     */
    public function test_without_databases_option_keeps_the_slot_database()
    {
        $before = $this->current_database_config();

        $after = $this->database_after_setup_callbacks('97', true, true);

        $this->assertSame($before, $after);
    }

    /**
     * CA2: en paralelo sobre una base que no es titular de slot, el ruteo corta con un mensaje claro y SIN ejecutar ninguna consulta:
     * nunca se conecta a otra base ni cambia la configuración.
     *
     * @return void
     */
    public function test_parallel_run_over_a_non_slot_database_stops_with_a_clear_message()
    {
        $key = $this->database_config_key();
        $original = config($key);
        $thrown = null;

        try {
            config([$key => 'tienda']);
            DB::connection()->enableQueryLog();
            DB::connection()->flushQueryLog();

            try {
                $this->run_setup_callbacks('97', true, false);
            } catch (RuntimeException $exception) {
                $thrown = $exception;
            }

            $queries = DB::connection()->getQueryLog();
            $database_in_config = config($key);
        } finally {
            config([$key => $original]);
            DB::purge();
        }

        $this->assertNotNull($thrown, 'El ruteo tendría que cortar con RuntimeException sobre una base que no es de slot.');
        $this->assertSame(
            "El paralelo de tienda-api sólo corre sobre una base de testing de slot (tienda_testing_sN); DB_DATABASE='tienda'",
            $thrown->getMessage()
        );
        $this->assertSame([], $queries, 'No se puede ejecutar SQL antes de validar la titular.');
        $this->assertSame('tienda', $database_in_config, 'La configuración no se tiene que mover a otra base.');
    }

    /**
     * CA3: `prepare()` deja en el destino las mismas tablas, la misma cantidad de filas por tabla y el mismo AUTO_INCREMENT que la
     * titular; borra el residuo `discount_order_escondida_test` que hubiera en el destino y no cambia la titular (mismo conjunto de
     * tablas y mismo `CHECKSUM TABLE users` antes y después).
     *
     * El destino es `<titular>_test_<900 + token>`: no choca con ninguna base de worker real (1..8) ni con otros workers que corran
     * este mismo test a la vez. Se borra siempre en `finally`.
     *
     * @return void
     */
    public function test_prepare_copies_tables_rows_and_auto_increment_and_drops_leftovers()
    {
        $slot = WorkerDatabase::slot_database();
        $target = $slot . '_test_' . (900 + (int) ($_SERVER['TEST_TOKEN'] ?? 0));
        $tables = ['users', 'buyers', 'online_price_types'];

        $tables_before = $this->tables_of($slot);
        $checksum_before = $this->checksum_of($slot, 'users');

        try {
            // Un residuo como el que dejan los tests que renombran tablas y fallan: tiene que desaparecer.
            DB::statement("DROP DATABASE IF EXISTS `{$target}`");
            DB::statement("CREATE DATABASE `{$target}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            DB::statement("CREATE TABLE `{$target}`.`discount_order_escondida_test` (id INT)");

            WorkerDatabase::prepare($slot, $target, $tables);

            $copied = $this->tables_of($target);
            sort($tables);

            $this->assertSame($tables, $copied, 'El destino tiene que tener exactamente las tablas pedidas, sin residuos.');
            $this->assertNotContains('discount_order_escondida_test', $copied);

            foreach ($tables as $table) {
                $this->assertSame(
                    $this->row_count_of($slot, $table),
                    $this->row_count_of($target, $table),
                    "La tabla {$table} tiene que tener las mismas filas que la titular."
                );
                $this->assertSame(
                    $this->auto_increment_of($slot, $table),
                    $this->auto_increment_of($target, $table),
                    "La tabla {$table} tiene que tener el mismo AUTO_INCREMENT que la titular."
                );
            }

            $this->assertSame($tables_before, $this->tables_of($slot), 'La titular no puede ganar ni perder tablas.');
            $this->assertSame($checksum_before, $this->checksum_of($slot, 'users'), 'La titular no puede cambiar.');
        } finally {
            DB::statement("DROP DATABASE IF EXISTS `{$target}`");
        }
    }

    /**
     * CA3: un destino inseguro o una titular que no es de slot cortan con excepción SIN ejecutar ningún SQL (el log de consultas
     * queda vacío). Los casos usan `{slot}` como comodín de la titular real, que recién se conoce con la aplicación levantada.
     *
     * @dataProvider unsafe_prepare_cases
     *
     * @param string $source Titular pedida (con `{slot}` por la titular real).
     * @param string $target Destino pedido (con `{slot}` por la titular real).
     *
     * @return void
     */
    public function test_prepare_refuses_unsafe_targets_without_running_sql(string $source, string $target)
    {
        $slot = WorkerDatabase::slot_database();
        $source = str_replace('{slot}', $slot, $source);
        $target = str_replace('{slot}', $slot, $target);
        $thrown = null;

        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();

        try {
            WorkerDatabase::prepare($source, $target);
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $queries = DB::connection()->getQueryLog();

        $this->assertNotNull($thrown, "prepare('{$source}', '{$target}') tendría que cortar con RuntimeException.");
        $this->assertSame([], $queries, 'Un destino inseguro no puede ejecutar ningún SQL.');
    }

    /**
     * Casos inseguros de CA3.
     *
     * @return array
     */
    public static function unsafe_prepare_cases(): array
    {
        return [
            'destino igual a la titular' => ['{slot}', '{slot}'],
            'destino de otra base' => ['{slot}', 'otra_base'],
            'destino con token cero' => ['{slot}', '{slot}_test_0'],
            'destino con token letra' => ['{slot}', '{slot}_test_x'],
            'destino con cero a la izquierda' => ['{slot}', '{slot}_test_01'],
            'destino con SQL pegado' => ['{slot}', '{slot}_test_1`; DROP DATABASE x; --'],
            'destino de otra titular' => ['{slot}', 'tienda_testing_s9999_test_1'],
            'titular que es la tienda' => ['tienda', 'tienda_test_1'],
            'titular con basura' => ['tienda_testing_s45x', 'tienda_testing_s45x_test_1'],
            'titular que ya es de worker' => ['{slot}_test_1', '{slot}_test_1_test_2'],
        ];
    }

    /**
     * Nombre de la conexión por defecto y clave de configuración de su base.
     *
     * @return string
     */
    private function database_config_key(): string
    {
        return 'database.connections.' . config('database.default') . '.database';
    }

    /**
     * Base configurada hoy para la conexión por defecto (sin conectarse).
     *
     * @return string
     */
    private function current_database_config(): string
    {
        return (string) config($this->database_config_key());
    }

    /**
     * Titular de slot de esta corrida: la base configurada sin el sufijo `_test_<N>` que ya le haya puesto un worker real. Se calcula
     * sin usar la clase bajo prueba, para que el rojo de hoy sea la base equivocada y no una clase que falta.
     *
     * @return string
     */
    private function slot_database_of_this_run(): string
    {
        return preg_replace('/_test_[0-9]+$/', '', $this->current_database_config());
    }

    /**
     * Corre los callbacks de `setUp` de un test sin trait, simulando un worker (o la serie), y devuelve la base configurada después.
     * Restaura la configuración, la conexión y `$_SERVER` al terminar.
     *
     * @param string $token Token del worker simulado.
     * @param bool $parallel Si se simula `LARAVEL_PARALLEL_TESTING`.
     * @param bool $without_databases Si se simula la opción `without_databases`.
     *
     * @return string
     */
    private function database_after_setup_callbacks(string $token, bool $parallel = true, bool $without_databases = false): string
    {
        $key = $this->database_config_key();
        $original = config($key);

        try {
            $this->run_setup_callbacks($token, $parallel, $without_databases);

            return (string) config($key);
        } finally {
            config([$key => $original]);
            DB::purge();
        }
    }

    /**
     * Simula el arranque de un test sin trait de base en un worker: llama a los callbacks de `setUp` que Laravel guarda en la
     * aplicación, con un caso de test anónimo que no usa ningún trait. Restaura `$_SERVER` y el resolvedor de token al terminar.
     *
     * @param string $token Token del worker simulado.
     * @param bool $parallel Si se simula `LARAVEL_PARALLEL_TESTING`.
     * @param bool $without_databases Si se simula la opción `without_databases`.
     *
     * @return void
     */
    private function run_setup_callbacks(string $token, bool $parallel, bool $without_databases): void
    {
        $had_flag = array_key_exists('LARAVEL_PARALLEL_TESTING', $_SERVER);
        $old_flag = $had_flag ? $_SERVER['LARAVEL_PARALLEL_TESTING'] : null;

        try {
            if ($parallel) {
                $_SERVER['LARAVEL_PARALLEL_TESTING'] = '1';
            } else {
                unset($_SERVER['LARAVEL_PARALLEL_TESTING']);
            }

            ParallelTesting::resolveTokenUsing(fn () => $token);
            ParallelTesting::resolveOptionsUsing(fn ($option) => $without_databases && $option === 'without_databases');

            ParallelTesting::callSetUpTestCaseCallbacks(new class {
            });
        } finally {
            if ($had_flag) {
                $_SERVER['LARAVEL_PARALLEL_TESTING'] = $old_flag;
            } else {
                unset($_SERVER['LARAVEL_PARALLEL_TESTING']);
            }
        }
    }

    /**
     * Nombres de las tablas base de una base, ordenados.
     *
     * @param string $database Nombre de la base.
     *
     * @return array
     */
    private function tables_of(string $database): array
    {
        $rows = DB::select(
            "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
            [$database]
        );

        return array_map(function ($row) {
            return $row->name;
        }, $rows);
    }

    /**
     * Cantidad de filas de una tabla de una base.
     *
     * @param string $database Nombre de la base.
     * @param string $table Nombre de la tabla.
     *
     * @return int
     */
    private function row_count_of(string $database, string $table): int
    {
        return (int) DB::selectOne("SELECT COUNT(*) AS total FROM `{$database}`.`{$table}`")->total;
    }

    /**
     * Valor de AUTO_INCREMENT de una tabla (null si no tiene contador).
     *
     * @param string $database Nombre de la base.
     * @param string $table Nombre de la tabla.
     *
     * @return int|null
     */
    private function auto_increment_of(string $database, string $table): ?int
    {
        $row = DB::selectOne(
            'SELECT AUTO_INCREMENT AS next_id FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$database, $table]
        );

        return $row->next_id === null ? null : (int) $row->next_id;
    }

    /**
     * Checksum de una tabla de una base (detecta cualquier cambio en sus filas).
     *
     * @param string $database Nombre de la base.
     * @param string $table Nombre de la tabla.
     *
     * @return string
     */
    private function checksum_of(string $database, string $table): string
    {
        $row = DB::selectOne("CHECKSUM TABLE `{$database}`.`{$table}`");

        return (string) $row->Checksum;
    }
}
