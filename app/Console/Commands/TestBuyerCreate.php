<?php

namespace App\Console\Commands;

use App\Http\Controllers\Helpers\TestBuyerAccessHelper;
use Illuminate\Console\Command;
use Throwable;

/**
 * `comprador-prueba:crear` — alta de un comprador de prueba para un comercio (misión tiendas-comprador-prueba).
 *
 * Crea el comprador sintético, su autorización explícita (quién, por qué, hasta cuándo) y el archivo 0600
 * con la credencial. La contraseña NUNCA se muestra: sólo se informa el id de la autorización, el email,
 * el vencimiento y la ruta del archivo. La lógica está en `TestBuyerAccessHelper::crear()`.
 */
class TestBuyerCreate extends Command
{
    /** Firma del comando y sus opciones. */
    protected $signature = 'comprador-prueba:crear
                            {--comercio= : Id del comercio (dueño) cuya tienda se va a verificar}
                            {--autorizado-por= : Quién autoriza el acceso de prueba}
                            {--motivo= : Para qué se autoriza}
                            {--dias= : Días de vigencia (1 a 30, por defecto 7)}
                            {--salida= : Ruta ABSOLUTA, fuera del repo, donde se escribe la credencial (archivo 0600)}';

    /** Descripción que muestra `artisan list`. */
    protected $description = 'Crea un comprador de prueba autorizado para la tienda de un comercio y guarda su credencial en un archivo 0600';

    /**
     * Ejecuta el alta.
     *
     * @return int  0 si se creó; 1 si faltan las tablas de empresa o algún dato no es válido (no se escribe nada).
     */
    public function handle()
    {
        if (!TestBuyerAccessHelper::esquema_disponible()) {
            $this->error(TestBuyerAccessHelper::MENSAJE_SIN_ESQUEMA);

            return 1;
        }

        try {
            $resultado = TestBuyerAccessHelper::crear(
                $this->option('comercio'),
                $this->option('autorizado-por'),
                $this->option('motivo'),
                $this->option('dias'),
                $this->option('salida')
            );
        } catch (Throwable $excepcion) {
            // Los mensajes de la validación no llevan secretos.
            $this->error($excepcion->getMessage());

            return 1;
        }

        // Sólo datos que no son secretos: la contraseña queda únicamente en el archivo.
        $this->info('Comprador de prueba creado.');
        $this->line('grant_id: '.$resultado['grant_id']);
        $this->line('email: '.$resultado['email']);
        $this->line('vence: '.$resultado['expires_at']);
        $this->line('credencial (archivo 0600): '.$resultado['archivo']);

        return 0;
    }
}
