<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Guarda de compatibilidad del esquema de autopartes (misión tienda-mis-vehiculos-y-equivalencias,
 * 10/12/2026).
 *
 * El esquema de esta base lo gobierna `empresa-api`: la migración `2026_12_15_100000` (misión 15) crea
 * de una sola vez las cinco piezas que usa la tienda para versiones, equivalencias y «Mis vehículos».
 * La tienda se despliega por cliente y los dos lados nunca llegan a producción el mismo día, así que esta
 * tienda va a correr contra bases que todavía no tienen nada de esto. Consultar una tabla inexistente o
 * una columna ausente revienta con un 500, por eso todo lo nuevo pregunta primero acá.
 *
 * Es UN interruptor y no cinco porque las cinco piezas llegan juntas en la misma migración:
 *   - tabla `vehicle_versions`;
 *   - columna `article_vehicle_compatibilities.vehicle_version_id`;
 *   - tabla `article_reference_codes`;
 *   - tabla `buyer_vehicles`;
 *   - columna `users.equivalences_share_vehicles`.
 *
 * Memoizado por request (bajo PHP-FPM muere con el proceso) y nunca en consola, porque un test que
 * esconde el esquema en caliente tiene que ver el cambio. Mismo molde que `DireccionesEsquemaHelper`.
 */
class AutopartsSchemaHelper
{
    /** @var bool|null Memo de `available()`. */
    private static $available = null;

    /** @var bool Para no repetir el aviso del log en cada chequeo del mismo proceso. */
    private static $warning_given = false;

    /**
     * True si la base tiene las cinco piezas del esquema de autopartes.
     *
     * Ante cualquier falla de conexión devuelve false (la tienda de siempre) y deja un aviso en el log.
     *
     * @return bool
     */
    public static function available(): bool
    {
        if (self::$available !== null && !app()->runningInConsole()) {
            return self::$available;
        }

        try {
            self::$available = Schema::hasTable('vehicle_versions')
                && Schema::hasColumn('article_vehicle_compatibilities', 'vehicle_version_id')
                && Schema::hasTable('article_reference_codes')
                && Schema::hasTable('buyer_vehicles')
                && Schema::hasColumn('users', 'equivalences_share_vehicles');
        } catch (\Throwable $exception) {
            Log::warning('AutopartsSchemaHelper: no se pudo consultar el esquema, se toma como no disponible: '.$exception->getMessage());
            self::$available = false;
        }

        if (!self::$available && !self::$warning_given) {
            self::$warning_given = true;
            Log::info(
                'AutopartsSchemaHelper: esta base todavía no tiene el esquema de autopartes (versiones, códigos de referencia, '
                .'buyer_vehicles). Llega con el release de empresa-api; hasta entonces la tienda se comporta como siempre.'
            );
        }

        return self::$available;
    }

    /**
     * Descarta la memoria del proceso. Para tests que cambian el esquema en caliente.
     *
     * @return void
     */
    public static function forget(): void
    {
        self::$available = null;
        self::$warning_given = false;
    }
}
