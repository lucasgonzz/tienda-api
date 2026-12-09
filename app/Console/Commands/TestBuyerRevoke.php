<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\TestBuyerAccessHelper;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * `comprador-prueba:revocar` — revoca la autorización de un comprador de prueba (misión tiendas-comprador-prueba).
 *
 * Marca quién y por qué, rota la contraseña y el «recordarme» del comprador (la credencial del archivo deja
 * de servir) y audita. La sesión que estuviera abierta se corta en su próxima request (middleware
 * `TestBuyerGuard`). Es idempotente. La lógica está en `TestBuyerAccessHelper::revocar()`.
 */
class TestBuyerRevoke extends Command
{
    /** Firma del comando y sus opciones. */
    protected $signature = 'comprador-prueba:revocar
                            {--grant= : Id de la autorización a revocar}
                            {--comercio= : Alternativa: revoca todas las autorizaciones vigentes de este comercio}
                            {--por= : Quién revoca}
                            {--motivo= : Por qué se revoca}';

    /** Descripción que muestra `artisan list`. */
    protected $description = 'Revoca el acceso de prueba (corta sesiones abiertas y rota la clave) de una autorización o de un comercio';

    /**
     * Ejecuta la revocación.
     *
     * @return int  0 si se revocó o ya estaba revocada; 1 si faltan las tablas de empresa o los datos no son válidos.
     */
    public function handle()
    {
        if (!TestBuyerAccessHelper::esquema_disponible()) {
            $this->error(TestBuyerAccessHelper::MENSAJE_SIN_ESQUEMA);

            return 1;
        }

        try {
            $revocadas = TestBuyerAccessHelper::revocar(
                $this->option('grant'),
                $this->option('comercio'),
                $this->option('por'),
                $this->option('motivo')
            );
        } catch (InvalidArgumentException $excepcion) {
            $this->error($excepcion->getMessage());

            return 1;
        }

        $this->info($revocadas > 0 ? 'Autorizaciones revocadas: '.$revocadas : 'No había nada para revocar (ya estaba revocado).');

        return 0;
    }
}
