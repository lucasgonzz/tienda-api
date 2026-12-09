<?php

namespace App\Http\Controllers\Helpers;

use App\Article;
use App\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;

/** Lectura del catálogo de compatibilidades cuyo esquema publica empresa-api. */
final class VehicleCompatibilityHelper
{
    /** La extensión se consulta antes de comprobar el esquema para no cargar tiendas comunes. */
    public static function enabled(?User $shop): bool
    {
        return $shop !== null && $shop->extencions->contains('slug', 'compatibilidad_vehiculos')
            && $shop->online_configuration !== null
            && Schema::hasTable('vehicle_brands')
            && Schema::hasTable('vehicle_models')
            && Schema::hasTable('article_vehicle_compatibilities');
    }

    /** Usa el mismo criterio que empresa-api para comparar nombres ingresados en el catálogo. */
    public static function normalizeName(string $name): string
    {
        return Str::lower(Str::squish(Str::ascii($name)));
    }

    /** Acepta el mismo rango de años que la compatibilidad cargada en empresa-api. */
    public static function validYear(int $year): bool
    {
        return $year >= 1886 && $year <= now()->year + 1;
    }

    /**
     * Lee un filtro completo. Sin ambos parámetros no agrega lecturas de extensión o esquema.
     *
     * @return array{model_id: int, year: int}|null
     */
    public static function selection(Request $request, int|string|null $commerce_id): ?array
    {
        $model_id = filter_var($request->query('vehicle_model_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $year = filter_var($request->query('vehicle_year'), FILTER_VALIDATE_INT);
        if ($model_id === false || $year === false || !self::validYear($year)
            || !self::enabled(ContextoDeComercio::comercio($commerce_id))) {
            return null;
        }

        return ['model_id' => $model_id, 'year' => $year];
    }

    /**
     * Acota antes de paginar. EXISTS mantiene un único resultado con intervalos solapados.
     *
     * @param array{model_id: int, year: int}|null $selection
     */
    public static function apply(Builder $articles, int|string|null $commerce_id, ?array $selection): void
    {
        if ($selection === null) {
            return;
        }

        // La ruta de categoría puede no traer una condición de dueño en su consulta original.
        $articles->where('articles.user_id', $commerce_id)
            ->whereExists(self::ownedFitments($commerce_id)
                ->selectRaw('1')
                ->whereColumn('fitment.article_id', 'articles.id')
                ->where('vehicle_model.id', $selection['model_id'])
                ->where('fitment.year_from', '<=', $selection['year'])
                ->where('fitment.year_to', '>=', $selection['year']))
            // Desempatar el orden del catálogo para que las páginas no repitan artículos.
            ->orderBy('articles.id');
    }

    /** Ofrece marcas con al menos un artículo visible para este comprador. */
    public static function brands(User $shop): array
    {
        return self::visibleFitments($shop)->distinct()
            ->orderBy('vehicle_brand.name')->orderBy('vehicle_brand.id')
            ->get(['vehicle_brand.id', 'vehicle_brand.name'])->all();
    }

    /** Ofrece modelos visibles de la marca seleccionada. */
    public static function models(User $shop, int $brand_id): array
    {
        return self::visibleFitments($shop)->where('vehicle_brand.id', $brand_id)->distinct()
            ->orderBy('vehicle_model.name')->orderBy('vehicle_model.id')
            ->get(['vehicle_model.id', 'vehicle_model.name'])->all();
    }

    /** Une años disponibles sin devolver duplicados ni expandir intervalos fuera del rango admitido. */
    public static function years(User $shop, int $brand_id, int $model_id): array
    {
        $intervals = self::visibleFitments($shop)
            ->where('vehicle_brand.id', $brand_id)
            ->where('vehicle_model.id', $model_id)
            ->distinct()->get(['fitment.year_from', 'fitment.year_to']);
        $years = [];

        foreach ($intervals as $interval) {
            $last_year = min(now()->year + 1, $interval->year_to);
            for ($year = max(1886, $interval->year_from); $year <= $last_year; $year++) {
                $years[$year] = true;
            }
        }

        $years = array_keys($years);
        rsort($years, SORT_NUMERIC);
        return $years;
    }

    /**
     * Traduce la identidad de la patente al catálogo del comercio, con visibilidad para el comprador.
     *
     * @param array{make: string, model: string, year: int} $identity
     * @return array{brand_id: int, brand: string, model_id: int, model: string, year: int}|null
     */
    public static function matchIdentity(User $shop, array $identity): ?array
    {
        $brand = self::matchName(DB::table('vehicle_brands')->where('user_id', $shop->id), $identity['make']);
        if ($brand === null) {
            return null;
        }

        $model = self::matchName(DB::table('vehicle_models')
            ->where('user_id', $shop->id)->where('vehicle_brand_id', $brand->id), $identity['model']);
        $year = $identity['year'];
        if ($model === null || !self::visibleFitments($shop)
            ->where('vehicle_model.id', $model->id)
            ->where('fitment.year_from', '<=', $year)->where('fitment.year_to', '>=', $year)->exists()) {
            return null;
        }

        return ['brand_id' => $brand->id, 'brand' => $brand->name, 'model_id' => $model->id, 'model' => $model->name, 'year' => $year];
    }

    /** Consulta intervalos cuyos artículos pasan los scopes vigentes de publicación, stock y lista. */
    private static function visibleFitments(User $shop): QueryBuilder
    {
        $articles = Article::query()->select('articles.id')->where('articles.user_id', $shop->id)
            ->checkOnline()->checkStock();

        return self::ownedFitments($shop->id)->whereIn('fitment.article_id', $articles->toBase());
    }

    /** Conserva el dueño en los tres niveles, aunque existan filas históricas inconsistentes. */
    private static function ownedFitments(int|string $commerce_id): QueryBuilder
    {
        return DB::table('article_vehicle_compatibilities as fitment')
            ->join('vehicle_models as vehicle_model', function (JoinClause $join) {
                $join->on('vehicle_model.id', '=', 'fitment.vehicle_model_id')
                    ->on('vehicle_model.user_id', '=', 'fitment.user_id');
            })
            ->join('vehicle_brands as vehicle_brand', function (JoinClause $join) {
                $join->on('vehicle_brand.id', '=', 'vehicle_model.vehicle_brand_id')
                    ->on('vehicle_brand.user_id', '=', 'vehicle_model.user_id');
            })
            ->where('fitment.user_id', $commerce_id);
    }

    /** El nombre completo tiene prioridad. La variante se admite sólo con el prefijo unívoco más largo. */
    private static function matchName(QueryBuilder $options, string $reported): ?stdClass
    {
        // Buscar por nombres indexados, sin recorrer el catálogo ni interpretar comodines del proveedor.
        $prefixes = [];
        $prefix = '';
        foreach (explode(' ', $reported) as $word) {
            $prefix = trim($prefix.' '.$word);
            $prefixes[] = $prefix;
        }

        $matches = $options->whereIn('normalized_name', $prefixes)
            ->orderByRaw('CHAR_LENGTH(normalized_name) DESC')
            ->limit(2)->get(['id', 'name', 'normalized_name']);

        if ($matches->count() === 2 && strlen($matches[0]->normalized_name) === strlen($matches[1]->normalized_name)) {
            return null;
        }

        return $matches->first();
    }
}
