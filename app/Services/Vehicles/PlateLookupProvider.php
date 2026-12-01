<?php

namespace App\Services\Vehicles;

/** Contrato de consulta de identidad técnica por patente. */
interface PlateLookupProvider
{
    /**
     * Devuelve la identidad técnica, o null si el origen confirmó que no la conoce.
     *
     * @return array{make: string, model: string, year: int}|null
     * @throws \RuntimeException Si el origen no pudo completar la consulta.
     */
    public function lookup(string $plate): ?array;
}
