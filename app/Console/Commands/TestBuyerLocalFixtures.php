<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\TestBuyerAccessHelper;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * `comprador-prueba:fixtures-locales` — crea dos comercios de ejemplo para la verificación local
 * (misión tiendas-comprador-prueba).
 *
 * SÓLO corre en entorno `local` o `testing` y contra una base cuyo nombre contenga «test»; en cualquier otro
 * caso sale con código 1 sin tocar nada. Imprime únicamente un JSON con los ids y slugs creados (dos
 * comercios, cada uno con un artículo disponible con stock 5 y uno agotado con stock 0). La lógica está en
 * `TestBuyerAccessHelper::fixtures_locales()`.
 */
class TestBuyerLocalFixtures extends Command
{
    /** Firma del comando (sin opciones). */
    protected $signature = 'comprador-prueba:fixtures-locales';

    /** Descripción que muestra `artisan list`. */
    protected $description = 'Crea dos comercios de ejemplo con un artículo disponible y uno agotado (sólo en local/testing con base de prueba)';

    /**
     * Ejecuta la creación de los comercios de ejemplo.
     *
     * @return int  0 si se crearon; 1 si el entorno o la base no son de prueba, o faltan las tablas de empresa.
     */
    public function handle()
    {
        // Primero el entorno: en producción no se hace nada más que negarse.
        if (!TestBuyerAccessHelper::entorno_permite_fixtures()) {
            $this->error('Las fixtures sólo se crean en entorno local/testing y con una base de prueba (nombre con «test»).');

            return 1;
        }

        if (!TestBuyerAccessHelper::esquema_disponible()) {
            $this->error(TestBuyerAccessHelper::MENSAJE_SIN_ESQUEMA);

            return 1;
        }

        try {
            $resultado = TestBuyerAccessHelper::fixtures_locales();
        } catch (RuntimeException $excepcion) {
            $this->error($excepcion->getMessage());

            return 1;
        }

        // La salida es sólo el JSON (así otro programa puede leerla).
        $this->line(json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return 0;
    }
}
