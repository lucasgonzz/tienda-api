<?php
namespace Tests\Feature\Buyer;

use App\Buyer;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Parallel\WorkerDatabase;
use Tests\TestCase;

/**
 * CA10 (ticket #201): tienda nueva contra una base de empresa todavía sin la columna
 * `online_configurations.repetir_contrasena_al_registrarse`. El registro debe funcionar como
 * con la opción apagada, sin error 500.
 *
 * Esconde la columna con RENAME (DDL, commit implícito: va fuera de toda transacción) y la
 * restaura SIEMPRE: en setUp, en finally y en tearDown, para no dejar rota la base del slot.
 */
class RegistroSinColumnaDeConfirmacionTest extends TestCase
{
    /** Nombre real de la columna de la opción. */
    const COLUMNA = 'repetir_contrasena_al_registrarse';

    /** Nombre temporal mientras está escondida. */
    const ESCONDIDA = 'repetir_contrasena_al_registrarse_oculta_t201';

    /** Restaura por si una corrida anterior murió a mitad. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->restaurar_columna();
    }

    /** Restaura siempre, aunque el test falle. */
    protected function tearDown(): void
    {
        $this->restaurar_columna();
        parent::tearDown();
    }

    /** Renombra la columna a un nombre temporal (idempotente). */
    private function esconder_columna()
    {
        if (Schema::hasColumn('online_configurations', self::COLUMNA)) {
            DB::statement('ALTER TABLE `online_configurations` RENAME COLUMN `'.self::COLUMNA.'` TO `'.self::ESCONDIDA.'`');
        }
    }

    /** Devuelve la columna a su nombre (idempotente). */
    private function restaurar_columna()
    {
        if (Schema::hasColumn('online_configurations', self::ESCONDIDA)) {
            DB::statement('ALTER TABLE `online_configurations` RENAME COLUMN `'.self::ESCONDIDA.'` TO `'.self::COLUMNA.'`');
        }
    }

    public function test_base_sin_la_columna_registra_como_apagada()
    {
        // Mismas guardas que RegistroConIndiceLegacyTest: DDL sólo en una base exclusiva del pool.
        $this->assertMatchesRegularExpression('/^tienda_testing_s[0-9]+$/', WorkerDatabase::slot_database(), 'El DDL sólo corre en una base exclusiva del pool de testing.');
        $this->assertSame(WorkerDatabase::expected_database(), DB::connection()->getDatabaseName(), 'El DDL sólo corre en una base exclusiva del pool de testing.');
        $this->assertTrue(Schema::hasColumn('online_configurations', self::COLUMNA), 'La base de test debe tener la columna antes de esconderla.');

        try {
            $this->esconder_columna();
            $this->assertFalse(Schema::hasColumn('online_configurations', self::COLUMNA));

            DB::beginTransaction();
            $comercio = User::create(['name' => 'Comercio sin columna', 'email' => Str::random(18).'@test.local', 'password' => bcrypt('prueba-local'), 'status' => 'commerce']);
            DB::table('online_configurations')->insert(['user_id' => $comercio->id, 'created_at' => now(), 'updated_at' => now()]);

            $respuesta = $this->postJson('/register', [
                'commerce_id' => $comercio->id, 'name' => 'Persona de Prueba', 'phone' => '3519876543',
                'email' => Str::random(18).'@test.local', 'password' => 'prueba-local', 'password_confirmation' => 'otra-cosa',
            ]);
            $respuesta->assertStatus(201);
            $this->assertStringNotContainsString('Server Error', $respuesta->getContent());
            $this->assertSame(1, Buyer::where('user_id', $comercio->id)->count());
        } finally {
            while (DB::transactionLevel() > 0) { DB::rollBack(); }
            $this->restaurar_columna();
        }

        $this->assertTrue(Schema::hasColumn('online_configurations', self::COLUMNA), 'La columna debe volver a existir.');
    }
}
