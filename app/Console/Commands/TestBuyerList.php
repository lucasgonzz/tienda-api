<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\TestBuyerAccessHelper;
use Illuminate\Console\Command;

/**
 * `comprador-prueba:listar` — lista las autorizaciones de compradores de prueba (misión tiendas-comprador-prueba).
 *
 * Muestra grant, comercio, email, estado (vigente, vencido, revocado), vencimiento, último uso y los últimos
 * eventos. Nunca muestra contraseñas, hashes ni tokens. La lógica está en `TestBuyerAccessHelper::listar()`.
 */
class TestBuyerList extends Command
{
    /** Firma del comando y sus opciones. */
    protected $signature = 'comprador-prueba:listar
                            {--comercio= : Sólo las autorizaciones de este comercio}';

    /** Descripción que muestra `artisan list`. */
    protected $description = 'Lista las autorizaciones de compradores de prueba y su estado (sin secretos)';

    /**
     * Ejecuta el listado.
     *
     * @return int  0 si se listó; 1 si faltan las tablas de empresa.
     */
    public function handle()
    {
        if (!TestBuyerAccessHelper::esquema_disponible()) {
            $this->error(TestBuyerAccessHelper::MENSAJE_SIN_ESQUEMA);

            return 1;
        }

        $filas = TestBuyerAccessHelper::listar($this->option('comercio'));

        if (count($filas) === 0) {
            $this->line('No hay autorizaciones de compradores de prueba.');

            return 0;
        }

        $this->table(['grant', 'comercio', 'email', 'estado', 'vence', 'ultimo uso', 'ultimos eventos'], $filas);

        return 0;
    }
}
