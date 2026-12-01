<?php

namespace App\Services\Vehicles;

use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** Elige el proveedor configurado y conserva únicamente su identidad técnica normalizada. */
final class PlateLookup
{
    /** Devuelve true si la tienda puede ofrecer la consulta por patente. */
    public static function configured(): bool
    {
        return config('vehicle_compatibility.plate_provider') === 'clasificar'
            && trim((string) config('vehicle_compatibility.clasificar_api_key')) !== ''
            && trim((string) config('app.key')) !== '';
    }

    /**
     * Consulta una patente normalizada y reutiliza una identificación o ausencia confirmada.
     *
     * @return array{make: string, model: string, year: int}|null
     */
    public function lookup(string $plate): ?array
    {
        // La clave incluye el proveedor, pero el valor cacheado nunca contiene el dominio.
        $provider_name = (string) config('vehicle_compatibility.plate_provider');
        $digest = hash_hmac('sha256', $provider_name.'|'.$plate, (string) config('app.key'));
        $key = 'vehicle-plate:'.$digest;
        $seconds = (int) config('vehicle_compatibility.plate_cache_seconds');

        // Un array vacío representa una ausencia confirmada. Un error nunca se guarda.
        $cached = Cache::get($key);
        if ($seconds > 0 && is_array($cached)) {
            return $cached ?: null;
        }

        // El candado evita repetir un cargo en búsquedas simultáneas de la misma patente.
        $store = Cache::getStore();
        if ($seconds > 0 && $store instanceof LockProvider) {
            return $store->lock($key.':lock', 8)->block(2, function () use ($key, $seconds, $plate) {
                return Cache::remember($key, $seconds, fn () => $this->identify($plate) ?? []) ?: null;
            });
        }

        if ($seconds <= 0) {
            return $this->identify($plate);
        }

        return Cache::remember($key, $seconds, fn () => $this->identify($plate) ?? []) ?: null;
    }

    /** Devuelve los datos técnicos normalizados o una ausencia confirmada. */
    private function identify(string $plate): ?array
    {
        // El adaptador es intercambiable sin cambios en el controlador ni en la caché.
        $provider = $this->provider();
        $vehicle = $provider->lookup($plate);
        if ($vehicle === null) {
            return null;
        }

        $make = VehicleCompatibilityHelper::normalizeName($vehicle['make']);
        $model = VehicleCompatibilityHelper::normalizeName($vehicle['model']);
        $year = $vehicle['year'];
        if ($make === '' || $model === '' || strlen($make) > 160 || strlen($model) > 160
            || !VehicleCompatibilityHelper::validYear($year)) {
            throw new RuntimeException('El proveedor devolvió una identidad de vehículo incompleta.');
        }

        return ['make' => $make, 'model' => $model, 'year' => $year];
    }

    /** Construye el adaptador habilitado en la configuración del servidor. */
    private function provider(): PlateLookupProvider
    {
        return match (config('vehicle_compatibility.plate_provider')) {
            'clasificar' => new ClasificarPlateLookupProvider(trim((string) config('vehicle_compatibility.clasificar_api_key'))),
            default => throw new RuntimeException('No hay un proveedor de patentes configurado.'),
        };
    }
}
