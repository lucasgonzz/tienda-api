<?php

namespace App\Http\Controllers\Helpers;

use App\Article;
use App\BuyerVehicle;
use App\User;
use Illuminate\Support\Facades\DB;

/**
 * Reglas de «Mis vehículos» del comprador (E3 del contrato): normalizar y validar lo que llega, resolver
 * los textos escritos a mano contra el catálogo del comercio y armar el JSON de cada vehículo.
 *
 * Sin `$request->validate()` a propósito (regla del repo): las reglas viven acá, igual que las de las
 * direcciones viven en `BuyerAddress::normalizar()`.
 *
 * Lo que escribe la tienda es sólo `buyer_vehicles`; el catálogo (`vehicle_*`) es de empresa y acá sólo se lee.
 */
class BuyerVehicleHelper
{
    /** Tope de vehículos guardados por comprador. */
    const MAX_PER_BUYER = 10;

    /** Largo máximo de marca, modelo y versión escritos a mano. */
    const MAX_TEXT = 80;

    /** Largo máximo del alias. */
    const MAX_ALIAS = 60;

    /** Largo máximo de la patente normalizada. */
    const MAX_PLATE = 12;

    /**
     * Valida y normaliza el alta de un vehículo y resuelve el catálogo del comercio.
     *
     * Con `model_id` los textos enviados se ignoran y salen del catálogo. Con `brand_id` sin modelo, o sin ids,
     * se resuelve por nombre normalizado marca → modelo → versión, y cada nivel sólo si se resolvió el anterior.
     *
     * @param array $input       Cuerpo del request (sólo se leen las claves del contrato).
     * @param int   $commerce_id Comercio del comprador (nunca sale del request).
     * @return array{data: array, errors: array} `data` con las columnas de `buyer_vehicles` (sin dueño) y
     *                                           `errors` con `campo => [mensajes]` (vacío si es válido).
     */
    public static function normalize_new(array $input, int $commerce_id): array
    {
        $errors = [];

        // Año: obligatorio, porque sin año no hay filtro posible.
        $year = filter_var($input['year'] ?? null, FILTER_VALIDATE_INT);
        if ($year === false || !VehicleCompatibilityHelper::validYear($year)) {
            $errors['year'] = ['Ingresá un año válido.'];
            $year = null;
        }

        $alias = self::normalize_alias($input['alias'] ?? null, $errors);
        $plate = self::normalize_plate($input['plate'] ?? null, $errors);
        $identity = self::resolve_identity($input, $commerce_id, $errors);

        $data = array_merge($identity, ['year' => $year, 'plate' => $plate, 'alias' => $alias]);

        return ['data' => $data, 'errors' => $errors];
    }

    /**
     * Normaliza el alias: sin espacios de más, vacío es null y hasta 60 caracteres.
     *
     * @param mixed $raw
     * @param array $errors Se le suma `alias` si es largo.
     * @return string|null
     */
    public static function normalize_alias($raw, array &$errors): ?string
    {
        $alias = self::clean($raw);
        if ($alias === '') {
            return null;
        }

        if (mb_strlen($alias) > self::MAX_ALIAS) {
            $errors['alias'] = ['El alias admite hasta '.self::MAX_ALIAS.' caracteres.'];
            return null;
        }

        return $alias;
    }

    /**
     * Normaliza la patente: mayúsculas sin separadores; vacía es null y hasta 12 caracteres.
     *
     * @param mixed $raw
     * @param array $errors Se le suma `plate` si es larga.
     * @return string|null
     */
    private static function normalize_plate($raw, array &$errors): ?string
    {
        $plate = is_scalar($raw) ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $raw)) : '';
        if ($plate === '') {
            return null;
        }

        if (strlen($plate) > self::MAX_PLATE) {
            $errors['plate'] = ['La patente es demasiado larga.'];
            return null;
        }

        return $plate;
    }

    /**
     * Resuelve marca, modelo y versión del vehículo (ids y textos) según las tres reglas del contrato.
     *
     * @param array $input
     * @param int   $commerce_id
     * @param array $errors Se le suman los errores por campo.
     * @return array Columnas vehicle_brand_id, vehicle_model_id, vehicle_version_id y los tres `*_text`.
     */
    private static function resolve_identity(array $input, int $commerce_id, array &$errors): array
    {
        $empty = [
            'vehicle_brand_id' => null, 'vehicle_model_id' => null, 'vehicle_version_id' => null,
            'brand_text' => '', 'model_text' => '', 'version_text' => null,
        ];

        $model_id = self::id_or_null($input['model_id'] ?? null);
        $brand_id = self::id_or_null($input['brand_id'] ?? null);
        $version_id = self::id_or_null($input['version_id'] ?? null);

        // Regla 1: con modelo del catálogo, todo sale del catálogo y los textos enviados se ignoran.
        if ($model_id !== null || self::was_sent($input, 'model_id')) {
            return self::resolve_from_model($model_id, $brand_id, $version_id, $commerce_id, $errors) ?? $empty;
        }

        // Regla 2: marca del catálogo y el modelo a mano.
        if ($brand_id !== null || self::was_sent($input, 'brand_id')) {
            $brand = $brand_id === null ? null : DB::table('vehicle_brands')->where('id', $brand_id)->where('user_id', $commerce_id)->first();
            if ($brand === null) {
                $errors['brand_id'] = ['Elegí una marca de la lista.'];
                return $empty;
            }
            $brand_text = $brand->name;
        } else {
            // Regla 3: sin ids, la marca se escribe y se intenta resolver por nombre.
            $brand = null;
            $brand_text = self::required_text($input['brand_text'] ?? null, 'brand_text', 'Ingresá la marca del vehículo.', $errors);
        }

        $model_text = self::required_text($input['model_text'] ?? null, 'model_text', 'Ingresá el modelo del vehículo.', $errors);
        $version_text = self::optional_text($input['version_text'] ?? null, 'version_text', $errors);
        if ($errors !== []) {
            return $empty;
        }

        return self::resolve_by_names($brand, $brand_text, $model_text, $version_text, $commerce_id);
    }

    /**
     * Regla 1: arma la identidad a partir de un `model_id` y valida marca y versión contra ese modelo.
     *
     * @param int|null $model_id
     * @param int|null $brand_id
     * @param int|null $version_id
     * @param int      $commerce_id
     * @param array    $errors
     * @return array|null null si hubo errores.
     */
    private static function resolve_from_model(?int $model_id, ?int $brand_id, ?int $version_id, int $commerce_id, array &$errors): ?array
    {
        $model = $model_id === null ? null : DB::table('vehicle_models')->where('id', $model_id)->where('user_id', $commerce_id)->first();
        $brand = $model === null ? null : DB::table('vehicle_brands')
            ->where('id', $model->vehicle_brand_id)->where('user_id', $commerce_id)->first();
        if ($model === null || $brand === null) {
            $errors['model_id'] = ['Elegí un modelo de la lista.'];
            return null;
        }

        // La marca, si viene, tiene que ser la del modelo.
        if ($brand_id !== null && (int) $brand->id !== $brand_id) {
            $errors['brand_id'] = ['Elegí una marca de la lista.'];
            return null;
        }

        $version = null;
        if ($version_id !== null) {
            $version = DB::table('vehicle_versions')->where('id', $version_id)
                ->where('user_id', $commerce_id)->where('vehicle_model_id', $model->id)->first();
            if ($version === null) {
                $errors['version_id'] = ['Elegí una versión de la lista.'];
                return null;
            }
        }

        return [
            'vehicle_brand_id' => (int) $brand->id, 'vehicle_model_id' => (int) $model->id,
            'vehicle_version_id' => $version === null ? null : (int) $version->id,
            'brand_text' => $brand->name, 'model_text' => $model->name,
            'version_text' => $version === null ? null : $version->name,
        ];
    }

    /**
     * Reglas 2 y 3: resuelve modelo y versión (y marca, si no vino) por nombre normalizado exacto.
     *
     * @param object|null $brand        Marca ya resuelta (regla 2), o null para intentar resolverla por nombre.
     * @param string      $brand_text
     * @param string      $model_text
     * @param string|null $version_text
     * @param int         $commerce_id
     * @return array
     */
    private static function resolve_by_names(?object $brand, string $brand_text, string $model_text, ?string $version_text, int $commerce_id): array
    {
        if ($brand === null) {
            $brand = DB::table('vehicle_brands')->where('user_id', $commerce_id)
                ->where('normalized_name', VehicleCompatibilityHelper::normalizeName($brand_text))->first();
        }

        // Cada nivel sólo si se resolvió el anterior.
        $model = $brand === null ? null : DB::table('vehicle_models')->where('user_id', $commerce_id)
            ->where('vehicle_brand_id', $brand->id)
            ->where('normalized_name', VehicleCompatibilityHelper::normalizeName($model_text))->first();
        $version = ($model === null || $version_text === null) ? null : DB::table('vehicle_versions')->where('user_id', $commerce_id)
            ->where('vehicle_model_id', $model->id)
            ->where('normalized_name', VehicleCompatibilityHelper::normalizeName($version_text))->first();

        return [
            'vehicle_brand_id' => $brand === null ? null : (int) $brand->id,
            'vehicle_model_id' => $model === null ? null : (int) $model->id,
            'vehicle_version_id' => $version === null ? null : (int) $version->id,
            'brand_text' => $brand === null ? $brand_text : $brand->name,
            'model_text' => $model === null ? $model_text : $model->name,
            'version_text' => $version === null ? $version_text : $version->name,
        ];
    }

    /**
     * Texto obligatorio: sin espacios de más, no vacío y hasta 80 caracteres.
     *
     * @param mixed  $raw
     * @param string $field   Clave del error.
     * @param string $missing Mensaje si falta.
     * @param array  $errors
     * @return string
     */
    private static function required_text($raw, string $field, string $missing, array &$errors): string
    {
        $text = self::clean($raw);
        if ($text === '') {
            $errors[$field] = [$missing];
        } elseif (mb_strlen($text) > self::MAX_TEXT) {
            $errors[$field] = ['Admite hasta '.self::MAX_TEXT.' caracteres.'];
        }

        return $text;
    }

    /**
     * Texto opcional: vacío es null; hasta 80 caracteres.
     *
     * @param mixed  $raw
     * @param string $field
     * @param array  $errors
     * @return string|null
     */
    private static function optional_text($raw, string $field, array &$errors): ?string
    {
        $text = self::clean($raw);
        if ($text === '') {
            return null;
        }

        if (mb_strlen($text) > self::MAX_TEXT) {
            $errors[$field] = ['Admite hasta '.self::MAX_TEXT.' caracteres.'];
        }

        return $text;
    }

    /**
     * Recorta y colapsa los espacios. Lo que no es texto escalar queda vacío.
     *
     * @param mixed $raw
     * @return string
     */
    public static function clean($raw): string
    {
        if (!is_scalar($raw)) {
            return '';
        }

        return trim((string) preg_replace('/\s+/u', ' ', (string) $raw));
    }

    /**
     * Entero >= 1 o null.
     *
     * @param mixed $raw
     * @return int|null
     */
    private static function id_or_null($raw): ?int
    {
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    /**
     * ¿El cliente mandó la clave con algún valor (aunque sea inválido)? Distingue «no vino» de «vino mal».
     *
     * @param array  $input
     * @param string $key
     * @return bool
     */
    private static function was_sent(array $input, string $key): bool
    {
        return array_key_exists($key, $input) && $input[$key] !== null && $input[$key] !== '';
    }

    /**
     * Arma el JSON de una lista de vehículos del mismo comprador (E3): nombres del catálogo cuando hay ids,
     * y `has_parts` calculado con las mismas reglas que el filtro del catálogo.
     *
     * Lee tres colecciones del catálogo y hasta 10 existencias de repuestos; el comercio de los scopes del
     * catálogo se fija acá.
     *
     * @param iterable<BuyerVehicle> $vehicles
     * @param User|null              $shop       Comercio del comprador.
     * @return array Lista de arrays con la forma del contrato.
     */
    public static function payloads(iterable $vehicles, ?User $shop): array
    {
        $vehicles = collect($vehicles);
        if ($vehicles->isEmpty() || $shop === null) {
            return [];
        }

        // Nombres actuales del catálogo (empresa puede renombrar): una consulta por nivel.
        $brands = DB::table('vehicle_brands')->where('user_id', $shop->id)
            ->whereIn('id', $vehicles->pluck('vehicle_brand_id')->filter()->unique()->all())->pluck('name', 'id');
        $models = DB::table('vehicle_models')->where('user_id', $shop->id)
            ->whereIn('id', $vehicles->pluck('vehicle_model_id')->filter()->unique()->all())->pluck('name', 'id');
        $versions = DB::table('vehicle_versions')->where('user_id', $shop->id)
            ->whereIn('id', $vehicles->pluck('vehicle_version_id')->filter()->unique()->all())->pluck('name', 'id');

        CatalogoPorListaHelper::fijar_el_comercio($shop->id);
        $share = (bool) ($shop->equivalences_share_vehicles ?? true);

        $result = [];
        foreach ($vehicles as $vehicle) {
            $result[] = [
                'id' => (int) $vehicle->id,
                'alias' => $vehicle->alias,
                'brand_id' => $vehicle->vehicle_brand_id === null ? null : (int) $vehicle->vehicle_brand_id,
                'brand' => $brands[$vehicle->vehicle_brand_id] ?? $vehicle->brand_text,
                'model_id' => $vehicle->vehicle_model_id === null ? null : (int) $vehicle->vehicle_model_id,
                'model' => $models[$vehicle->vehicle_model_id] ?? $vehicle->model_text,
                'version_id' => $vehicle->vehicle_version_id === null ? null : (int) $vehicle->vehicle_version_id,
                'version' => $versions[$vehicle->vehicle_version_id] ?? $vehicle->version_text,
                'year' => $vehicle->year === null ? null : (int) $vehicle->year,
                'plate' => $vehicle->plate,
                'is_default' => (bool) $vehicle->is_default,
                'in_catalog' => $vehicle->vehicle_model_id !== null,
                'has_parts' => self::has_parts($vehicle, (int) $shop->id, $share),
            ];
        }

        return $result;
    }

    /**
     * ¿Hay al menos un artículo visible (online, con stock, de la lista del comprador) que sirva para el vehículo?
     *
     * @param BuyerVehicle $vehicle
     * @param int          $commerce_id
     * @param bool         $share Herencia por equivalencias del comercio.
     * @return bool
     */
    private static function has_parts(BuyerVehicle $vehicle, int $commerce_id, bool $share): bool
    {
        if ($vehicle->vehicle_model_id === null || $vehicle->year === null) {
            return false;
        }

        $articles = Article::query()->where('articles.user_id', $commerce_id)->checkOnline()->checkStock();
        VehicleFitmentHelper::apply_to_articles(
            $articles, $commerce_id, (int) $vehicle->vehicle_model_id, (int) $vehicle->year,
            $vehicle->vehicle_version_id === null ? null : (int) $vehicle->vehicle_version_id, $share
        );

        return $articles->exists();
    }
}
