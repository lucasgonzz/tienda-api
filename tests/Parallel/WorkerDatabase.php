<?php

namespace Tests\Parallel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Testing\ParallelTesting as ParallelTestingService;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use RuntimeException;
use Tests\CreatesApplication;

/**
 * Aislamiento de la base de datos de cada worker cuando la suite corre en paralelo (`php artisan test --parallel`).
 *
 * 🔴 POR QUÉ EXISTE. Laravel sólo cambia a `<titular>_test_<token>` las clases que usan `DatabaseTransactions`,
 * `DatabaseMigrations`, `DatabaseTruncation` o `RefreshDatabase` (`Illuminate\Testing\Concerns\TestDatabases`). Las demás corren
 * en la titular, que comparten TODOS los workers: 32 de las 102 clases de tienda-api no tienen trait, y varias hacen DDL real
 * (crean, renombran y borran tablas para reproducir esquemas viejos del ERP). Dos workers haciendo DDL sobre la misma titular
 * produjeron 19 rojos que no existen en serie (`Table 'client_offers' doesn't exist` / `already exists`). Además tienda-api NO
 * tiene migraciones (el esquema es de empresa-api), así que Laravel crea `<titular>_test_N` VACÍA: hasta hoy había que precargarla
 * a mano desde afuera del repo, y con más de seis workers quedaban bases vacías.
 *
 * Una lista de clases "en serie" no sirve: ya estaba incompleta el día que se escribió (le faltaba `RegistroConIndiceLegacyTest`)
 * y cada clase nueva sin trait vuelve a caer en la titular. Esta clase hace el aislamiento por construcción:
 *
 *  1. Como extensión de PHPUnit (`<extensions><bootstrap>` en phpunit.xml) corre UNA VEZ por worker de ParaTest, antes de cualquier
 *     test, y le clona al worker una base completa propia (`prepare()`): mismas tablas, filas y AUTO_INCREMENT que la titular.
 *     Los workers clonan a la vez, cada uno la suya. Fuera de un worker (serie, proceso principal de ParaTest, un `phpunit` hijo
 *     que hereda `TEST_TOKEN`) queda inerte (`must_prepare()`).
 *  2. Como callback de `ParallelTesting::setUpTestCase` (lo registra `Tests\CreatesApplication`) manda TODO test, tenga trait o no,
 *     a la base de su worker (`route_test_case()`).
 *  3. Esa misma base se exporta al ENTORNO del proceso (`DB_DATABASE`, y `DATABASE_URL` si la conexión la usa) mientras dura el test, y
 *     se restaura al terminar (`restore_environment()`): ver el 🔴 de `route_test_case()`.
 *
 * Nada de esto toca la titular salvo para leerla, ni se aplica a otra base que no sea una titular de slot
 * (`tienda_testing_s<N>`): ver `assert_slot_database()`.
 */
class WorkerDatabase implements Extension
{
    /**
     * Máximo de workers cuando `TEST_PARALLEL_MAX_WORKERS` falta o no es un entero positivo.
     *
     * @var int
     */
    private const DEFAULT_MAX_WORKERS = 6;

    /**
     * Forma de una titular de slot: `tienda_testing_s<N>`. `\z` (y no `$`) para no aceptar un salto de línea al final.
     *
     * @var string
     */
    private const SLOT_PATTERN = '/^tienda_testing_s[0-9]+\z/';

    /**
     * Entero positivo sin ceros a la izquierda (un token de worker válido).
     *
     * @var string
     */
    private const TOKEN_PATTERN = '/^[1-9][0-9]*\z/';

    /**
     * Valor que tenían (`false` = sin definir) las variables de entorno que el ruteo exportó, tomado ANTES de la primera exportación.
     * Vacío cuando no hay nada exportado.
     *
     * @var array<string, string|false>
     */
    private static $original_environment = [];

    /**
     * Valor que el ruteo dejó en cada variable de entorno exportada (el último). Sólo informativo: la restauración es incondicional.
     *
     * @var array<string, string>
     */
    private static $exported_environment = [];

    /**
     * Extensión de PHPUnit: prepara la base del worker, una sola vez por proceso worker de ParaTest.
     *
     * Corre después de aplicar el `<php>` de phpunit.xml y antes del primer test. Si no se cumplen las condiciones de
     * `must_prepare()` no hace nada. Si el token supera el máximo (`TEST_PARALLEL_MAX_WORKERS`), corta ANTES de crear o clonar
     * ninguna base.
     *
     * @param Configuration $configuration Configuración de PHPUnit (no se usa).
     * @param Facade $facade Fachada de extensiones de PHPUnit (no se usa).
     * @param ParameterCollection $parameters Parámetros de la extensión (no se usan).
     *
     * @return void
     *
     * @throws RuntimeException Si el worker supera el máximo, la titular no es de slot o el clon falla.
     */
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $inside_worker = class_exists(\ParaTest\WrapperRunner\ApplicationForWrapperWorker::class, false);

        if (! self::must_prepare($_SERVER, $inside_worker)) {
            return;
        }

        $token = $_SERVER['TEST_TOKEN'];
        $app = null;

        try {
            // Primero el límite: un worker de más no tiene que llegar a crear una base.
            self::assert_token($token, self::max_workers());

            // La aplicación se arma sólo para leer la titular de la configuración y conectarse. Se descarta al terminar.
            $creator = new class {
                use CreatesApplication;
            };
            $app = $creator->createApplication();

            $slot = self::slot_database_from((string) $app['config']->get(self::database_config_key($app)));

            self::assert_slot_database($slot);

            $started_at = microtime(true);
            $target = self::worker_database_name($slot, $token);

            self::prepare($slot, $target);

            self::log_prepare($token, $slot, $target, microtime(true) - $started_at);
        } catch (RuntimeException $exception) {
            self::stop_worker($exception->getMessage());
        } finally {
            if ($app !== null) {
                DB::disconnect();
                $app->flush();
            }
        }
    }

    /**
     * Corta el worker con un mensaje claro en la salida de errores.
     *
     * 🔴 NO alcanza con lanzar la excepción: PHPUnit atrapa los errores de una extensión, los anota como "advertencia del runner" y SIGUE
     * corriendo los tests. Medido con `--processes=7` y el máximo en 6: el worker 7 siguió y Laravel le creó una `<titular>_test_7`
     * VACÍA para las clases con `DatabaseTransactions`, con errores `Table ... doesn't exist` en los tests que le tocaron. Un worker
     * sin su base completa no tiene que correr ningún test, así que se termina el proceso: ParaTest informa que el worker murió.
     *
     * @param string $message Qué salió mal y qué hacer.
     *
     * @return void
     */
    private static function stop_worker(string $message): void
    {
        fwrite(STDERR, PHP_EOL . '[WorkerDatabase] ' . $message . PHP_EOL);

        exit(1);
    }

    /**
     * Decide si la extensión tiene que preparar una base. Es una función pura (recibe `$_SERVER` y si el proceso es un worker de
     * ParaTest) para poder probarla sin clonar nada.
     *
     * Actúa sólo si se cumplen las cuatro condiciones: el proceso es un worker de ParaTest, `LARAVEL_PARALLEL_TESTING` tiene valor,
     * hay un `TEST_TOKEN` entero positivo y nadie pidió `without_databases` (`LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES`).
     *
     * @param array $server Valores de `$_SERVER`.
     * @param bool $inside_worker Si el proceso es un worker de ParaTest.
     *
     * @return bool
     */
    public static function must_prepare(array $server, bool $inside_worker): bool
    {
        if (! $inside_worker || empty($server['LARAVEL_PARALLEL_TESTING'])) {
            return false;
        }

        if (! self::is_valid_token($server['TEST_TOKEN'] ?? null)) {
            return false;
        }

        return empty($server['LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES']);
    }

    /**
     * Registra en la aplicación el callback que manda cada test a la base de su worker. Lo llama
     * `Tests\CreatesApplication::createApplication()` en cada aplicación nueva (hay una por test).
     *
     * El callback de `ParallelTesting::setUpTestCase` sólo corre en paralelo (Laravel lo guarda con `inParallel()`), así que en
     * serie no hace nada. Si la aplicación no tiene el servicio de testing en paralelo (no corre en consola) no registra nada.
     *
     * @return void
     */
    public static function register(): void
    {
        if (! app()->bound(ParallelTestingService::class)) {
            return;
        }

        ParallelTesting::setUpTestCase(function () {
            WorkerDatabase::route_test_case();
        });

        // El entorno exportado vale mientras dura el test: al terminar vuelve a como estaba (además, `createApplication()` lo
        // restaura antes de cada arranque, por si este callback no corrió).
        ParallelTesting::tearDownTestCase(function () {
            WorkerDatabase::restore_environment();
        });
    }

    /**
     * Manda el test que está por correr a la base de su worker, tenga o no un trait de base de datos.
     *
     * 🔴 Corre en TODOS los tests (no sólo en los que Laravel rutea por su cuenta). Para una clase con `DatabaseTransactions`
     * Laravel ya cambió a la misma base antes de que corra este callback, así que acá no cambia nada. No abre ninguna conexión:
     * sólo cambia la configuración y vacía la conexión (`DB::purge()`) para que la próxima consulta use la base nueva.
     *
     * 🔴 `config()` vive en la memoria de ESTE proceso: un hijo lanzado con `proc_open` (un test que arranca otro intérprete PHP con
     * `getenv()` y hace `bootstrap()` de Laravel) relee su entorno y se conectaba a la TITULAR, no a la base del worker. Con
     * `OrderEmailsTest::test_concurrente_claim_en_dos_procesos_y_huerfano_no_reintentable` el hijo no encontraba el pedido
     * (`ModelNotFoundException`) y, si en vez de leer hubiera escrito, habría ensuciado la titular compartida por todos los workers. Por eso
     * la base del worker se exporta TAMBIÉN al entorno (`export_database_to_environment()`), aunque Laravel ya hubiera cambiado la
     * configuración (clases con `DatabaseTransactions`). No lo "simplifiques" a sólo `config()`.
     *
     * Límites conocidos de esa exportación (documentados, no cubiertos):
     * - Sólo es `putenv()`. Un hijo cuyo entorno sale de `getenv()` o de `proc_open` con entorno `null` la ve. Un `Symfony\Component\Process\Process`
     *   sin entorno explícito arma el suyo priorizando `$_ENV`/`$_SERVER`, que acá no se tocan a propósito, y por eso hereda la titular: ese test
     *   tiene que pasarle `DB_DATABASE` en el entorno del proceso.
     * - Si en mitad de un test se vuelve a arrancar la aplicación (`refreshApplication()` / `createApplication()`), `restore_environment()` devuelve
     *   el entorno a la titular y no se vuelve a rutear hasta el test siguiente: lo que se lance después de eso en ese mismo test no ve la base
     *   del worker.
     *
     * @return void
     *
     * @throws RuntimeException Si la titular configurada no es una titular de slot.
     */
    public static function route_test_case(): void
    {
        if (ParallelTesting::option('without_databases')) {
            return;
        }

        $current = (string) config(self::database_config_key());
        $slot = self::slot_database_from($current);

        // Antes de cualquier consulta: el paralelo nunca corre ni clona sobre una base que no es de testing.
        if (preg_match(self::SLOT_PATTERN, $slot) !== 1) {
            throw new RuntimeException(
                "El paralelo de tienda-api sólo corre sobre una base de testing de slot (tienda_testing_sN); DB_DATABASE='{$slot}'"
            );
        }

        $target = self::worker_database_name($slot, ParallelTesting::token());

        // Antes del corte por "ya está ruteada": los hijos no leen la configuración de este proceso sino su entorno.
        self::export_database_to_environment($target);

        if ($current === $target) {
            return;
        }

        DB::purge();

        $default = config('database.default');
        $url = config("database.connections.{$default}.url");

        // Igual que Laravel (`TestDatabases::switchToDatabase`): si la conexión se arma con una URL, la base va en la URL.
        if ($url) {
            config(["database.connections.{$default}.url" => preg_replace('/^(.*)(\/[\w-]*)(\??.*)$/', "$1/{$target}$3", $url)]);
        }

        config([self::database_config_key() => $target]);
    }

    /**
     * Exporta la base del worker al entorno del proceso (`putenv`) para que los hijos lanzados con `proc_open` la vean.
     *
     * Sólo toca `DB_DATABASE` y, si la conexión se arma con una URL (`DATABASE_URL` en el entorno), la base dentro de esa URL; nunca
     * agrega ni cambia otra variable (ninguna credencial). Sólo escribe con `putenv()`, no en `$_SERVER`/`$_ENV`: Laravel lee de ahí primero,
     * así que las aplicaciones de este proceso siguen viendo la titular configurada y ahí no cambia nada. Guarda el valor original (la
     * primera vez) para `restore_environment()`.
     *
     * @param string $target Base del worker (`<titular>_test_<N>`, ya validada).
     *
     * @return void
     */
    private static function export_database_to_environment(string $target): void
    {
        self::export_environment('DB_DATABASE', $target);

        $url = getenv('DATABASE_URL');

        if (is_string($url) && $url !== '') {
            // Misma sustitución que Laravel (`TestDatabases::switchToDatabase`) y que `route_test_case()` para la configuración.
            self::export_environment('DATABASE_URL', preg_replace('/^(.*)(\/[\w-]*)(\??.*)$/', "$1/{$target}$3", $url));
        }
    }

    /**
     * Pone una variable en el entorno del proceso recordando cómo estaba antes de la primera exportación.
     *
     * @param string $name Nombre de la variable.
     * @param string $value Valor a exportar.
     *
     * @return void
     */
    private static function export_environment(string $name, string $value): void
    {
        if (! array_key_exists($name, self::$original_environment)) {
            self::$original_environment[$name] = getenv($name);
        }

        putenv($name . '=' . $value);

        self::$exported_environment[$name] = $value;
    }

    /**
     * Devuelve el entorno a como estaba antes del ruteo: las variables exportadas vuelven a su valor original (o se borran si no existían).
     *
     * 🔴 Es incondicional a propósito: durante un test la base del proceso es del ruteo, no del test. Si sólo se restaurara cuando la
     * variable sigue valiendo lo exportado, un test (o un tearDown) que dejara otro valor —incluso el de su propio worker— lo arrastraría
     * al test siguiente de ese worker, que lo tomaría como "original".
     *
     * Es idempotente y no hace nada si no hay nada exportado (serie, `without_databases`, proceso principal). La llama el callback de
     * `tearDown` y `Tests\CreatesApplication::createApplication()` (antes de cada arranque), así que ninguna aplicación nueva ni ningún hijo
     * posterior hereda la base del test anterior.
     *
     * @return void
     */
    public static function restore_environment(): void
    {
        foreach (self::$original_environment as $name => $original) {
            putenv($original === false ? $name : $name . '=' . $original);
        }

        self::$original_environment = [];
        self::$exported_environment = [];
    }

    /**
     * Titular de slot de esta corrida: la base configurada sin el sufijo `_test_<N>` que ya le haya puesto un worker.
     * No se guarda en ningún lado: se deduce de la configuración, que en cada aplicación nueva vuelve a ser la titular.
     *
     * @return string
     */
    public static function slot_database(): string
    {
        return self::slot_database_from((string) config(self::database_config_key()));
    }

    /**
     * Base en la que tiene que estar conectado el test que está corriendo: la de su worker en paralelo, la titular en serie
     * (o con `without_databases`). Es la referencia de las guardas de nombre de base de los tests.
     *
     * @return string
     */
    public static function expected_database(): string
    {
        $slot = self::slot_database();
        $token = ParallelTesting::token();

        if (empty($_SERVER['LARAVEL_PARALLEL_TESTING']) || ! $token || ParallelTesting::option('without_databases')) {
            return $slot;
        }

        return self::worker_database_name($slot, $token);
    }

    /**
     * Nombre de la base de un worker: la titular de slot más `_test_<token>`.
     *
     * @param string $slot_database Titular de slot (`tienda_testing_s<N>`).
     * @param int|string $token Token del worker (entero positivo).
     *
     * @return string
     *
     * @throws RuntimeException Si la titular no es de slot o el token no es un entero positivo.
     */
    public static function worker_database_name(string $slot_database, $token): string
    {
        self::assert_slot_database($slot_database);

        return $slot_database . '_test_' . self::normalize_token($token);
    }

    /**
     * Acepta sólo una titular de slot (`tienda_testing_s<N>`). Rechaza la base de la tienda, una base de hosting, una titular
     * incompleta o con basura al final, una base de worker (ya con sufijo) y el vacío.
     *
     * @param string $name Nombre de la base.
     *
     * @return void
     *
     * @throws RuntimeException Si no es una titular de slot.
     */
    public static function assert_slot_database(string $name): void
    {
        if (preg_match(self::SLOT_PATTERN, $name) !== 1) {
            throw new RuntimeException("La base '{$name}' no es una titular de slot de testing (tienda_testing_sN).");
        }
    }

    /**
     * Cantidad máxima de workers: el entero positivo de `TEST_PARALLEL_MAX_WORKERS` (del entorno del proceso, que `cc-php` reenvía)
     * o 6 si falta o es inválida. Nunca ilimitado.
     *
     * @return int
     */
    public static function max_workers(): int
    {
        $raw = $_SERVER['TEST_PARALLEL_MAX_WORKERS'] ?? getenv('TEST_PARALLEL_MAX_WORKERS');

        return self::parse_max_workers(is_scalar($raw) ? (string) $raw : null);
    }

    /**
     * Interpreta el valor crudo de `TEST_PARALLEL_MAX_WORKERS`: un entero positivo se respeta; cualquier otra cosa (null, vacío,
     * cero, negativo, texto, decimal) vale el máximo por defecto.
     *
     * @param string|null $raw Valor crudo.
     *
     * @return int
     */
    public static function parse_max_workers(?string $raw): int
    {
        if ($raw !== null && preg_match(self::TOKEN_PATTERN, trim($raw)) === 1) {
            return (int) trim($raw);
        }

        return self::DEFAULT_MAX_WORKERS;
    }

    /**
     * Corta si el token del worker supera el máximo permitido. El número del mensaje es el token del worker: como los tokens van de
     * 1 a `--processes`, que exista el worker N quiere decir que se pidió al menos `--processes=N`.
     *
     * @param int|string $token Token del worker.
     * @param int $max Máximo de workers.
     *
     * @return void
     *
     * @throws RuntimeException Si el token no es un entero positivo o supera el máximo.
     */
    public static function assert_token($token, int $max): void
    {
        $number = self::normalize_token($token);

        if ($number > $max) {
            throw new RuntimeException(
                "--processes={$number} supera el máximo de {$max} workers de tienda-api; bajá --processes o exportá TEST_PARALLEL_MAX_WORKERS"
            );
        }
    }

    /**
     * Guarda de nombre de base de un subproceso de test (`tests/Fixtures/solicitud_recuperacion.php`). En serie (sin token) acepta
     * sólo una titular de slot. En un worker con token T acepta sólo exactamente `<titular>_test_T`: ni la base de otro worker, ni la
     * titular sin sufijo, ni la base de la tienda. Es una igualdad exacta (no una regex más ancha), así que la guarda no se debilita.
     *
     * @param string $database Base que el test le pasa al subproceso.
     * @param string|null $token `TEST_TOKEN` del worker, o null/vacío en serie.
     *
     * @return bool
     */
    public static function is_allowed_in_subprocess(string $database, ?string $token): bool
    {
        if ($token === null || $token === '') {
            return preg_match(self::SLOT_PATTERN, $database) === 1;
        }

        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return false;
        }

        return preg_match('/^tienda_testing_s[0-9]+_test_' . $token . '\z/', $database) === 1;
    }

    /**
     * Clona la titular en la base de un worker: borra el destino si existía (también los residuos `*_escondida_test` que dejan los
     * tests que renombran tablas y fallan) y lo vuelve a crear con el mismo juego de caracteres y collation, con las mismas tablas,
     * las mismas filas y el mismo AUTO_INCREMENT. Sobre la titular sólo lee.
     *
     * Antes de ejecutar cualquier SQL valida que `$source` sea una titular de slot y que `$target` sea exactamente
     * `$source . '_test_' . <entero ≥ 1>`. Si la titular tiene vistas, triggers o rutinas (hoy ninguna) corta con una excepción:
     * esta copia no las lleva y no se acepta una copia parcial en silencio.
     *
     * @param string $source Titular de slot.
     * @param string $target Base del worker (`<titular>_test_<N>`).
     * @param array|null $tables Tablas a copiar (null = todas las tablas base de la titular).
     *
     * @return void
     *
     * @throws RuntimeException Si el origen o el destino son inseguros, la titular tiene objetos que no se copian o el resultado no
     *                          tiene la cantidad de tablas esperada.
     */
    public static function prepare(string $source, string $target, ?array $tables = null): void
    {
        self::assert_slot_database($source);

        if (preg_match('/^' . preg_quote($source, '/') . '_test_[1-9][0-9]*\z/', $target) !== 1) {
            throw new RuntimeException("El destino '{$target}' no es exactamente '{$source}_test_<N>' con N entero positivo.");
        }

        foreach ($tables ?? [] as $table) {
            if (! is_string($table) || preg_match('/^[A-Za-z0-9_]+\z/', $table) !== 1) {
                throw new RuntimeException('Nombre de tabla inválido para copiar: ' . (is_string($table) ? "'{$table}'" : gettype($table)) . '.');
            }
        }

        $schema = DB::selectOne(
            'SELECT DEFAULT_CHARACTER_SET_NAME AS charset, DEFAULT_COLLATION_NAME AS collation FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?',
            [$source]
        );

        if ($schema === null) {
            throw new RuntimeException("La titular '{$source}' no existe.");
        }

        self::assert_only_tables($source);

        $source_tables = DB::select(
            "SELECT TABLE_NAME AS name, AUTO_INCREMENT AS next_id FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
            [$source]
        );

        if ($tables !== null) {
            $wanted = array_flip($tables);
            $source_tables = array_values(array_filter($source_tables, function ($row) use ($wanted) {
                return isset($wanted[$row->name]);
            }));

            if (count($source_tables) !== count($wanted)) {
                throw new RuntimeException("La titular '{$source}' no tiene todas las tablas pedidas.");
            }
        }

        DB::statement("DROP DATABASE IF EXISTS `{$target}`");
        DB::statement("CREATE DATABASE `{$target}` DEFAULT CHARACTER SET {$schema->charset} COLLATE {$schema->collation}");

        foreach ($source_tables as $row) {
            DB::statement("CREATE TABLE `{$target}`.`{$row->name}` LIKE `{$source}`.`{$row->name}`");
            DB::statement("INSERT INTO `{$target}`.`{$row->name}` SELECT * FROM `{$source}`.`{$row->name}`");

            // El contador de la titular puede ser mayor que max(id)+1 (ids de filas ya borradas): se conserva igual.
            if ($row->next_id !== null) {
                DB::statement('ALTER TABLE `' . $target . '`.`' . $row->name . '` AUTO_INCREMENT = ' . (int) $row->next_id);
            }
        }

        $copied = (int) DB::selectOne(
            "SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'",
            [$target]
        )->total;

        if ($copied !== count($source_tables)) {
            throw new RuntimeException("El clon de '{$source}' en '{$target}' tiene {$copied} tablas y se esperaban " . count($source_tables) . '.');
        }
    }

    /**
     * Corta si la titular tiene vistas, triggers o rutinas: `prepare()` sólo copia tablas, y una copia parcial en silencio daría
     * resultados distintos entre serie y paralelo sin que nadie lo note.
     *
     * @param string $source Titular de slot.
     *
     * @return void
     *
     * @throws RuntimeException Si hay algún objeto que la copia no lleva.
     */
    private static function assert_only_tables(string $source): void
    {
        $objects = [
            'vistas' => 'SELECT COUNT(*) AS total FROM information_schema.VIEWS WHERE TABLE_SCHEMA = ?',
            'triggers' => 'SELECT COUNT(*) AS total FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?',
            'rutinas' => 'SELECT COUNT(*) AS total FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ?',
        ];

        foreach ($objects as $label => $sql) {
            $total = (int) DB::selectOne($sql, [$source])->total;

            if ($total > 0) {
                throw new RuntimeException("La titular '{$source}' tiene {$total} {$label} y el clon por worker sólo copia tablas.");
            }
        }
    }

    /**
     * Convierte un token en entero positivo.
     *
     * @param mixed $token Entero positivo, o texto con sólo dígitos y sin ceros a la izquierda.
     *
     * @return int
     *
     * @throws RuntimeException Si no es un entero positivo.
     */
    private static function normalize_token($token): int
    {
        if (! self::is_valid_token($token)) {
            throw new RuntimeException("El token de worker '" . (is_scalar($token) ? $token : gettype($token)) . "' no es un entero positivo.");
        }

        return (int) $token;
    }

    /**
     * Dice si un valor es un token de worker válido (entero positivo sin ceros a la izquierda).
     *
     * @param mixed $token Valor a revisar.
     *
     * @return bool
     */
    private static function is_valid_token($token): bool
    {
        if (is_int($token)) {
            return $token >= 1;
        }

        return is_string($token) && preg_match(self::TOKEN_PATTERN, $token) === 1;
    }

    /**
     * Quita el sufijo `_test_<N>` de un nombre de base (si lo tiene).
     *
     * @param string $database Nombre de base configurado.
     *
     * @return string
     */
    private static function slot_database_from(string $database): string
    {
        return preg_replace('/_test_[0-9]+\z/', '', $database);
    }

    /**
     * Clave de configuración de la base de la conexión por defecto.
     *
     * @param \Illuminate\Contracts\Foundation\Application|null $app Aplicación (null = la actual).
     *
     * @return string
     */
    private static function database_config_key($app = null): string
    {
        $default = $app ? $app['config']->get('database.default') : config('database.default');

        return "database.connections.{$default}.database";
    }

    /**
     * Anota cuánto tardó el clon de un worker (para ver si el costo se come la ganancia del paralelo). Nunca rompe la corrida: es sólo
     * un registro, en `storage/logs/clon-de-workers-en-tests.log`.
     *
     * @param string|int $token Token del worker.
     * @param string $slot Titular.
     * @param string $target Base del worker.
     * @param float $seconds Duración del clon.
     *
     * @return void
     */
    private static function log_prepare($token, string $slot, string $target, float $seconds): void
    {
        try {
            $line = sprintf("%s worker=%s origen=%s destino=%s segundos=%.2f\n", date('Y-m-d H:i:s'), $token, $slot, $target, $seconds);

            file_put_contents(storage_path('logs/clon-de-workers-en-tests.log'), $line, FILE_APPEND);
        } catch (\Throwable $exception) {
            // Registro de auditoría: si no se puede escribir, el worker sigue igual.
        }
    }
}
