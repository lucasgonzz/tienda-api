<?php

namespace App\Services\Vehicles;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Consulta básica de Clasificar V2, disponible en su plan gratuito. */
final class ClasificarPlateLookupProvider implements PlateLookupProvider
{
    /** Recibe la credencial del servidor para autenticar cada consulta. */
    public function __construct(private readonly string $api_key)
    {
    }

    /** {@inheritDoc} */
    public function lookup(string $plate): ?array
    {
        try {
            // La respuesta se consume una sola vez y sin redirecciones que reenvíen la clave.
            $response = Http::acceptJson()->withHeaders(['X-API-Key' => $this->api_key])
                ->connectTimeout(2)->timeout(4)->withoutRedirecting()
                ->get('https://api.clasific.ar/v2/vehicles/'.$plate);
        } catch (ConnectionException) {
            // El mensaje original puede incluir la patente en la URL del proveedor.
            throw new RuntimeException('No se pudo consultar el proveedor de patentes.');
        }

        if (!$response->ok() || $response->json('success') !== true) {
            throw new RuntimeException('El proveedor no completó la consulta de patente.');
        }

        if ($response->json('found') === false) {
            return null;
        }

        // Extraer sólo la identidad técnica y descartar los demás campos del proveedor.
        $vehicle = $response->json('data');
        if ($response->json('found') !== true || !is_array($vehicle)
            || !is_string($vehicle['make'] ?? null) || !is_string($vehicle['model'] ?? null)
            || !is_int($vehicle['year'] ?? null)) {
            throw new RuntimeException('El proveedor devolvió una identidad de vehículo incompleta.');
        }

        return ['make' => $vehicle['make'], 'model' => $vehicle['model'], 'year' => $vehicle['year']];
    }
}
