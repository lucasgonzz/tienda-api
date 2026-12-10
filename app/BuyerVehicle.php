<?php

namespace App;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Un vehículo que el comprador guardó en su perfil («Mis vehículos», extensión Autopartes).
 *
 * La tabla `buyer_vehicles` la crea `empresa-api` (migración 2026_12_15_100000, misión 15) y hay bases
 * donde todavía no existe: 🔴 nunca se consulta sin preguntarle antes a
 * `VehicleCompatibilityHelper::autoparts_enabled()`.
 *
 * Los ids del catálogo (`vehicle_*_id`) son opcionales: un auto fuera del catálogo del comercio queda sólo
 * con sus textos. Siempre se acota por `user_id` (el comercio) y por `buyer_id` (el comprador de la sesión).
 *
 * Mismos `$fillable` y `$casts` que `App\Models\BuyerVehicle` de empresa-api.
 */
class BuyerVehicle extends Model
{
    /** @var string */
    protected $table = 'buyer_vehicles';

    /** @var array Columnas asignables en masa. */
    protected $fillable = [
        'user_id', 'buyer_id', 'vehicle_brand_id', 'vehicle_model_id', 'vehicle_version_id',
        'brand_text', 'model_text', 'version_text', 'year', 'plate', 'alias', 'is_default',
    ];

    /** @var array Tipos de las columnas (enteros y booleanos reales en el JSON). */
    protected $casts = [
        'user_id' => 'integer', 'buyer_id' => 'integer', 'vehicle_brand_id' => 'integer',
        'vehicle_model_id' => 'integer', 'vehicle_version_id' => 'integer', 'year' => 'integer',
        'is_default' => 'boolean',
    ];

    /**
     * Sin relaciones que precargar. Se declara igual por convención de los modelos del repo.
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeWithAll($query)
    {
        return $query;
    }
}
