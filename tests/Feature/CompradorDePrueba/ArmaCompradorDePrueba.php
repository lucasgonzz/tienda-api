<?php

namespace Tests\Feature\CompradorDePrueba;

use App\Article;
use App\Buyer;
use App\Category;
use App\OnlineConfiguration;
use App\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Fixtures de los tests de la misión tiendas-comprador-prueba (26/11/2026).
 *
 * Qué arma:
 *   - dos comercios sintéticos (A y B) en la MISMA base, cada uno con su configuración online, una
 *     categoría y dos artículos: «Artículo disponible de prueba» (stock 5) y «Artículo agotado de
 *     prueba» (stock 0). Dos comercios en la misma base es el caso difícil del aislamiento: misma
 *     tabla `buyers`, mismo servidor;
 *   - compradores de prueba creados SIEMPRE por el comando `comprador-prueba:crear` (nunca a mano), de
 *     modo que cada test ejerce el alta real y lee la credencial del archivo 0600 como la leería
 *     quien la use;
 *   - un comprador «real» (mail normal) para los controles de que nada cambia para los demás;
 *   - helpers para iniciar sesión por `POST /login` (login real, sin `actingAs`), para pedir con esa
 *     sesión y para leer la auditoría.
 *
 * ── Réplica del esquema de empresa-api para tests ─────────────────────────────────────────────
 *
 * Las dos tablas nuevas (`test_buyer_grants` y `test_buyer_audit_events`) las crea empresa-api
 * (dueña de las migraciones). tienda-api no tiene migraciones, así que para poder probar la lógica
 * de tienda sin depender de que empresa-api ya esté mergeada, `replicarEsquemaDeEmpresaParaTests()`
 * las crea SÓLO si no existen, con las columnas exactas del contrato (PLAN §2). Cuando la base de
 * testing ya viene migrada desde el worktree de empresa-api, no hace nada.
 *
 * El DDL de MySQL hace commit implícito: si corriera sobre la conexión del test rompería el
 * `DatabaseTransactions` (los datos creados antes del DDL quedarían sin rollback). Por eso se corre
 * en una conexión APARTE (misma configuración, otro PDO) y antes de crear cualquier dato. Las
 * tablas quedan en la base de testing (es esquema, no datos); todo lo demás se va con el rollback.
 *
 * ── Contratos que estos helpers dan por hechos (PLAN §2) ──────────────────────────────────────
 *
 *   - comandos `comprador-prueba:crear|revocar|listar|fixtures-locales`;
 *   - email de prueba = `cp-<owner>-<16 hex>@comprador-prueba.invalid`;
 *   - archivo de credencial JSON 0600 con `owner_id`, `grant_id`, `email`, `password`, `expires_at`.
 *
 * Ninguna contraseña se escribe en la salida de los tests: sólo viaja en variables locales.
 */
trait ArmaCompradorDePrueba
{
    /** Dominio reservado (RFC 2606) que marca a un comprador como «de prueba». */
    const DOMINIO_DE_PRUEBA = '@comprador-prueba.invalid';

    /** Tabla de autorizaciones (contrato con empresa-api). */
    const TABLA_GRANTS = 'test_buyer_grants';

    /** Tabla de auditoría (contrato con empresa-api). */
    const TABLA_EVENTOS = 'test_buyer_audit_events';

    /** Nombre de la conexión auxiliar que sólo se usa para el DDL de la réplica. */
    const CONEXION_DDL = 'comprador_prueba_ddl';

    /**
     * Directorio temporal (fuera de `base_path()`) donde los comandos escriben la credencial.
     *
     * @var string
     */
    protected $directorio_salida;

    /**
     * Se llama desde el `setUp()` de cada clase, DESPUÉS de `parent::setUp()`.
     *
     * Deja el esquema listo (réplica si hace falta) y crea el directorio temporal de credenciales.
     *
     * @return void
     */
    protected function prepararCompradorDePrueba()
    {
        $this->replicarEsquemaDeEmpresaParaTests();

        $this->directorio_salida = sys_get_temp_dir().'/comprador-prueba-test-'.Str::random(12);
        mkdir($this->directorio_salida, 0700, true);
    }

    /**
     * Se llama desde el `tearDown()` de cada clase, ANTES de `parent::tearDown()`: borra las
     * credenciales que los comandos escribieron.
     *
     * @return void
     */
    protected function limpiarCompradorDePrueba()
    {
        if ($this->directorio_salida && is_dir($this->directorio_salida)) {
            foreach (glob($this->directorio_salida.'/*') ?: [] as $archivo) {
                @unlink($archivo);
            }
            @rmdir($this->directorio_salida);
        }
    }

    /**
     * Réplica del esquema de empresa-api para tests: crea las dos tablas nuevas si no existen.
     *
     * Columnas e índices EXACTOS del PLAN §2 (sin FK, sin unique). Corre en una conexión aparte para
     * no cerrar la transacción del test (ver el docblock del trait).
     *
     * @return void
     */
    protected function replicarEsquemaDeEmpresaParaTests()
    {
        $base = config('database.default');
        config(['database.connections.'.self::CONEXION_DDL => config('database.connections.'.$base)]);

        $esquema = Schema::connection(self::CONEXION_DDL);

        if (!$esquema->hasTable(self::TABLA_GRANTS)) {
            $esquema->create(self::TABLA_GRANTS, function ($table) {
                $table->bigIncrements('id');
                // Comercio dueño de la autorización (users.id). `owner_id` y no `user_id` a propósito.
                $table->unsignedBigInteger('owner_id')->default(0);
                // Comprador de prueba autorizado (buyers.id).
                $table->unsignedBigInteger('buyer_id')->default(0);
                $table->string('authorized_by', 80);
                $table->string('reason', 255);
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->string('revoked_by', 80)->nullable();
                $table->string('revoke_reason', 255)->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
                $table->index('owner_id', 'tbg_owner_idx');
                $table->index('buyer_id', 'tbg_buyer_idx');
            });
        }

        if (!$esquema->hasTable(self::TABLA_EVENTOS)) {
            $esquema->create(self::TABLA_EVENTOS, function ($table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('grant_id')->nullable();
                $table->unsignedBigInteger('owner_id')->nullable();
                $table->unsignedBigInteger('buyer_id')->nullable();
                $table->string('event', 40);
                $table->string('detail', 255)->nullable();
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                // Sin updated_at: la auditoría no se edita.
                $table->timestamp('created_at')->nullable();
                $table->index('grant_id', 'tbae_grant_idx');
                $table->index('owner_id', 'tbae_owner_idx');
            });
        }

        // Cierra el PDO auxiliar: sólo servía para el DDL.
        DB::purge(self::CONEXION_DDL);
    }

    // ------------------------------------------------------------------------------------------
    // Comercios y artículos
    // ------------------------------------------------------------------------------------------

    /**
     * Comercio nuevo (dueño, `owner_id` nulo) con su configuración online que muestra agotados.
     *
     * @param  string  $etiqueta  «A», «B»… sólo para distinguirlos en los mensajes.
     * @return \App\User
     */
    protected function comercioConTienda($etiqueta = 'A')
    {
        $comercio = User::create([
            'name'     => 'Comercio '.$etiqueta.' Comprador Prueba Test',
            'email'    => 'cp-comercio-'.strtolower($etiqueta).'-'.Str::random(10).'@test.local',
            'password' => bcrypt('secreto'),
            'status'   => 'commerce',
        ]);

        OnlineConfiguration::create([
            'user_id'                      => $comercio->id,
            'show_articles_without_images' => 1,
            'show_articles_without_stock'  => 1,
        ]);

        return $comercio;
    }

    /**
     * Una tienda completa: comercio, categoría y los dos artículos de la verificación.
     *
     * @param  string  $etiqueta
     * @return array  ['comercio', 'categoria', 'disponible' (stock 5), 'agotado' (stock 0)]
     */
    protected function armarTienda($etiqueta)
    {
        $comercio = $this->comercioConTienda($etiqueta);

        $categoria = Category::create([
            'name'    => 'Categoria '.$etiqueta.' '.Str::random(6),
            'user_id' => $comercio->id,
        ]);

        return [
            'comercio'   => $comercio,
            'categoria'  => $categoria,
            'disponible' => $this->articuloDeTienda($comercio, $categoria, 'Artículo disponible de prueba', 5),
            'agotado'    => $this->articuloDeTienda($comercio, $categoria, 'Artículo agotado de prueba', 0),
        ];
    }

    /**
     * Un artículo publicado del comercio con el stock indicado.
     *
     * @param  \App\User      $comercio
     * @param  \App\Category  $categoria
     * @param  string         $nombre
     * @param  int            $stock
     * @return \App\Article
     */
    protected function articuloDeTienda(User $comercio, Category $categoria, $nombre, $stock)
    {
        return Article::create([
            'name'        => $nombre,
            'slug'        => Str::slug($nombre).'-'.Str::random(8),
            'user_id'     => $comercio->id,
            'category_id' => $categoria->id,
            'status'      => 'active',
            'online'      => 1,
            'stock'       => $stock,
            'final_price' => 100,
        ]);
    }

    // ------------------------------------------------------------------------------------------
    // Compradores
    // ------------------------------------------------------------------------------------------

    /**
     * Comprador REAL (mail normal, sin autorización de prueba) con contraseña conocida.
     *
     * @param  \App\User  $comercio
     * @param  string     $password
     * @return \App\Buyer
     */
    protected function compradorReal(User $comercio, $password = 'clave-de-comprador-real')
    {
        return Buyer::create([
            'name'     => 'Comprador Real Test',
            'email'    => 'real-'.Str::random(10).'@example.com',
            'phone'    => '3440000009',
            'password' => bcrypt($password),
            'user_id'  => $comercio->id,
        ]);
    }

    /**
     * Crea un comprador de prueba con el comando real y lee su credencial del archivo 0600.
     *
     * Falla el test (con la salida del comando, que nunca trae la contraseña) si el comando no sale
     * con código 0.
     *
     * @param  \App\User  $comercio
     * @param  array      $opciones  `dias`, `autorizado_por`, `motivo`.
     * @return array  ['buyer', 'email', 'password', 'grant_id', 'archivo', 'owner_id', 'salida_del_comando']
     */
    protected function crearCompradorDePrueba(User $comercio, array $opciones = [])
    {
        $archivo = $this->directorio_salida.'/'.Str::random(10).'.json';

        $codigo = Artisan::call('comprador-prueba:crear', [
            '--comercio'       => $comercio->id,
            '--autorizado-por' => isset($opciones['autorizado_por']) ? $opciones['autorizado_por'] : 'lucas@test',
            '--motivo'         => isset($opciones['motivo']) ? $opciones['motivo'] : 'verificar la tienda en un test',
            '--dias'           => isset($opciones['dias']) ? $opciones['dias'] : 7,
            '--salida'         => $archivo,
        ]);
        $salida = Artisan::output();

        $this->assertSame(0, $codigo, 'comprador-prueba:crear tenía que salir con código 0. Salida: '.$salida);
        $this->assertFileExists($archivo);

        $credencial = json_decode(file_get_contents($archivo), true);
        $this->assertIsArray($credencial, 'El archivo de credencial tiene que ser un JSON.');

        return [
            'buyer'              => Buyer::where('email', $credencial['email'])->first(),
            'email'              => $credencial['email'],
            'password'           => $credencial['password'],
            'grant_id'           => (int) $credencial['grant_id'],
            'owner_id'           => (int) $credencial['owner_id'],
            'archivo'            => $archivo,
            'salida_del_comando' => $salida,
        ];
    }

    /**
     * Revoca con el comando real. Devuelve el código de salida.
     *
     * @param  int  $grant_id
     * @return int
     */
    protected function revocarCompradorDePrueba($grant_id)
    {
        return Artisan::call('comprador-prueba:revocar', [
            '--grant'  => $grant_id,
            '--por'    => 'lucas@test',
            '--motivo' => 'fin de la verificación en un test',
        ]);
    }

    // ------------------------------------------------------------------------------------------
    // HTTP con sesión real
    // ------------------------------------------------------------------------------------------

    /**
     * Login REAL por `POST /login` (sin `actingAs`): el que usa el formulario de la tienda.
     *
     * La sesión queda en el store de sesión del test, que persiste entre requests (driver `array`).
     *
     * @param  string  $email
     * @param  string  $password
     * @param  int     $commerce_id
     * @return \Illuminate\Testing\TestResponse
     */
    protected function iniciarSesion($email, $password, $commerce_id)
    {
        Auth::forgetGuards();

        return $this->json('POST', '/login', [
            'email'       => $email,
            'password'    => $password,
            'commerce_id' => $commerce_id,
        ]);
    }

    /**
     * Pide con la sesión ya abierta, simulando un proceso nuevo por request.
     *
     * En producción cada request es un proceso PHP: el guard vuelve a leer la sesión y re-consulta al
     * comprador. En los tests el guard sería el mismo objeto de todo el test y arrastraría el
     * usuario cacheado; `forgetGuards()` lo olvida para que cada request lea la sesión de nuevo. No
     * toca la sesión (la que abrió el login sigue siendo la misma).
     *
     * @param  string  $metodo
     * @param  string  $uri
     * @param  array   $datos
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedirConSesion($metodo, $uri, array $datos = [])
    {
        Auth::forgetGuards();

        return $this->json($metodo, $uri, $datos);
    }

    // ------------------------------------------------------------------------------------------
    // Lectura de la base (grants y auditoría)
    // ------------------------------------------------------------------------------------------

    /**
     * Fila del grant.
     *
     * @param  int  $grant_id
     * @return object|null
     */
    protected function grant($grant_id)
    {
        return DB::table(self::TABLA_GRANTS)->where('id', $grant_id)->first();
    }

    /**
     * Eventos de auditoría, opcionalmente de un tipo y de un comercio, en orden de inserción.
     *
     * @param  string|null  $evento
     * @param  int|null     $owner_id
     * @return \Illuminate\Support\Collection
     */
    protected function eventos($evento = null, $owner_id = null)
    {
        $consulta = DB::table(self::TABLA_EVENTOS)->orderBy('id');

        if (!is_null($evento)) {
            $consulta->where('event', $evento);
        }
        if (!is_null($owner_id)) {
            $consulta->where('owner_id', $owner_id);
        }

        return $consulta->get();
    }

    /**
     * Cantidad de filas de una tabla para un comercio (para afirmar «0 filas nuevas»).
     *
     * @param  string  $tabla
     * @return int
     */
    protected function filasDe($tabla)
    {
        return DB::table($tabla)->count();
    }

    /**
     * Línea de carrito como la manda la tienda (mismo formato que los demás tests de carrito).
     *
     * @param  \App\Article  $articulo
     * @param  int           $cantidad
     * @return array
     */
    protected function lineaDeCarrito(Article $articulo, $cantidad = 1)
    {
        return [
            'id'          => $articulo->id,
            'user_id'     => $articulo->user_id,
            'name'        => $articulo->name,
            'final_price' => $articulo->final_price,
            'cost'        => null,
            'amount'      => $cantidad,
            'pivot'       => ['amount' => $cantidad, 'notes' => null, 'variant_id' => null],
        ];
    }
}
