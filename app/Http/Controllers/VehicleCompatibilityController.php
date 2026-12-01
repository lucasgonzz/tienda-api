<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\CatalogoPorListaHelper;
use App\Http\Controllers\Helpers\ContextoDeComercio;
use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Services\Vehicles\PlateLookup;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Expone el selector de vehículos y una consulta opcional de patente para el comprador. */
final class VehicleCompatibilityController extends Controller
{
    /** Devuelve el siguiente nivel del selector según la marca y el modelo elegidos. */
    public function options(Request $request, string $commerce_id): JsonResponse
    {
        $shop = ContextoDeComercio::comercio($commerce_id);
        if (!VehicleCompatibilityHelper::enabled($shop)) {
            return response()->json(['message' => 'El buscador de vehículos no está disponible.'], 404);
        }

        $validator = Validator::make($request->query(), [
            'brand_id' => ['required_with:model_id', 'integer', 'min:1'],
            'model_id' => ['integer', 'min:1'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Elegí una marca y un modelo válidos.', 'errors' => $validator->errors()], 422);
        }

        CatalogoPorListaHelper::fijar_el_comercio($commerce_id);
        $selection = $validator->validated();
        if (isset($selection['model_id'])) {
            return response()->json(['years' => VehicleCompatibilityHelper::years($shop, $selection['brand_id'], $selection['model_id'])]);
        }

        if (isset($selection['brand_id'])) {
            return response()->json(['models' => VehicleCompatibilityHelper::models($shop, $selection['brand_id'])]);
        }

        return response()->json(['brands' => VehicleCompatibilityHelper::brands($shop)]);
    }

    /** Busca una patente argentina y propone la identidad registrada por el propio comercio. */
    public function plate(Request $request, string $commerce_id, PlateLookup $lookup): JsonResponse
    {
        $shop = ContextoDeComercio::comercio($commerce_id);
        if (!VehicleCompatibilityHelper::enabled($shop) || !PlateLookup::configured()) {
            return response()->json(['message' => 'La búsqueda por patente no está disponible. Elegí tu vehículo manualmente.'], 404);
        }

        // Quitar sólo separadores de presentación y admitir los dos formatos argentinos de autos.
        $input = $request->input('plate');
        $plate = is_string($input) && strlen($input) <= 24 ? strtoupper(preg_replace('/[\s-]+/', '', $input)) : '';
        if (!preg_match('/\A(?:[A-Z]{3}[0-9]{3}|[A-Z]{2}[0-9]{3}[A-Z]{2})\z/', $plate)) {
            return response()->json(['message' => 'Ingresá una patente válida o elegí tu vehículo manualmente.'], 422);
        }

        $retry_after = $this->plateRetryAfter($request);
        if ($retry_after > 0) {
            return response()->json(['message' => 'Hiciste demasiadas búsquedas. Volvé a intentar más tarde o elegí tu vehículo manualmente.'], 429)
                ->header('Retry-After', $retry_after);
        }

        try {
            $identity = $lookup->lookup($plate);
        } catch (RuntimeException|LockTimeoutException) {
            return response()->json(['message' => 'No pudimos consultar la patente. Elegí tu vehículo manualmente.'], 503);
        }

        CatalogoPorListaHelper::fijar_el_comercio($commerce_id);
        $vehicle = $identity === null ? null : VehicleCompatibilityHelper::matchIdentity($shop, $identity);
        if ($vehicle === null) {
            return response()->json(['message' => 'No encontramos repuestos para esa patente. Elegí tu vehículo manualmente.'], 404);
        }

        return response()->json(['vehicle' => $vehicle]);
    }

    /** Registra un intento por IP o devuelve los segundos que debe esperar el comprador. */
    private function plateRetryAfter(Request $request): int
    {
        // El contador y el candado tienen que usar el mismo almacén en todos los workers.
        $cache = Cache::store(config('cache.limiter'));
        $store = $cache->getStore();
        if (!($store instanceof LockProvider) || $store instanceof ArrayStore || $store instanceof NullStore) {
            // El almacén file de recuperación ya existe para topes que deben sobrevivir a cada proceso.
            $cache = Cache::store('password_reset');
            $store = $cache->getStore();
        }

        $rate_key = 'vehicle-plate-ip:'.hash('sha256', (string) $request->ip());
        $limit = max(1, (int) config('vehicle_compatibility.plate_requests_per_minute'));
        $limiter = new RateLimiter($cache);

        // Proteger la lectura y la escritura juntas. FileStore no incrementa de forma atómica.
        // El candado se libera antes de consultar al proveedor, aunque éste llegue a fallar.
        $retry_after = $store->lock($rate_key.':admission', 5)->get(function () use ($limiter, $rate_key, $limit) {
            if ($limiter->tooManyAttempts($rate_key, $limit)) {
                return max(1, $limiter->availableIn($rate_key));
            }

            $limiter->hit($rate_key, 60);
            return 0;
        });

        return $retry_after === false ? 1 : $retry_after;
    }
}
