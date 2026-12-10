<?php

namespace App\Http\Controllers\Helpers;

use App\Article;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Reglas únicas de «qué artículos sirven para un vehículo», lado tienda: coincidencia por versión (R1),
 * herencia por equivalencias (R3) y «sirve para» de un artículo (R4).
 *
 * Port de empresa-api VehicleFitmentHelper@b6e549256, con los mismos nombres públicos. Cambiar los dos
 * juntos: `VehicleFitmentParityTest` repite la tabla de verdad de empresa contra este archivo.
 *
 * Una diferencia deliberada: el EXISTS propio de `apply_to_articles()` conserva los joins a
 * `vehicle_models` y `vehicle_brands` del mismo dueño que la tienda ya tenía en 1.6.9 (protección contra
 * filas históricas inconsistentes). Sólo cambia el resultado con filas cuyo modelo es de otro dueño o no
 * existe.
 *
 * Sólo se llama con `AutopartsSchemaHelper::available()` en true.
 */
class VehicleFitmentHelper
{
    /** Valor de `vehicle_version_id` que significa «sirve para todas las versiones». */
    const VERSION_ALL = 0;

    /**
     * ¿Un artículo sin vehículos propios toma los de sus equivalentes? Lee la configuración del comercio.
     *
     * Port de empresa-api VehicleFitmentHelper::shares_vehicles_by_equivalence; cambiar los dos juntos.
     *
     * @param int $owner_id Comercio dueño.
     * @return bool null o inexistente se interpreta como encendida.
     */
    public static function shares_vehicles_by_equivalence(int $owner_id): bool
    {
        $value = DB::table('users')->where('id', $owner_id)->value('equivalences_share_vehicles');

        return $value === null ? true : (bool) $value;
    }

    /**
     * R1: restringe una consulta de compatibilidades a un modelo, un año y (si hay) una versión.
     *
     * @param Builder|EloquentBuilder $query   Consulta sobre `article_vehicle_compatibilities`.
     * @param string                  $alias   Alias de esa tabla en la consulta.
     * @param int                     $owner_id
     * @param int                     $vehicle_model_id
     * @param int                     $year
     * @param int|null                $vehicle_version_id Con versión: esa y las de «todas»; sin versión: todas.
     * @return void
     */
    private static function constrain($query, string $alias, int $owner_id, int $vehicle_model_id, int $year, ?int $vehicle_version_id): void
    {
        $query->where("{$alias}.user_id", $owner_id)
            ->where("{$alias}.vehicle_model_id", $vehicle_model_id)
            ->where("{$alias}.year_from", '<=', $year)
            ->where("{$alias}.year_to", '>=', $year);

        if ($vehicle_version_id !== null) {
            $query->whereIn("{$alias}.vehicle_version_id", [self::VERSION_ALL, $vehicle_version_id]);
        }
    }

    /**
     * R1: compatibilidades propias que coinciden con el vehículo.
     *
     * Port de empresa-api VehicleFitmentHelper::fitments_query; cambiar los dos juntos.
     *
     * @param int      $owner_id
     * @param int      $vehicle_model_id
     * @param int      $year
     * @param int|null $vehicle_version_id
     * @return Builder Filas de article_vehicle_compatibilities (alias f).
     */
    public static function fitments_query(int $owner_id, int $vehicle_model_id, int $year, ?int $vehicle_version_id = null): Builder
    {
        $query = DB::table('article_vehicle_compatibilities as f')
            ->join('vehicle_models as m', function ($join) {
                $join->on('m.id', '=', 'f.vehicle_model_id')->on('m.user_id', '=', 'f.user_id');
            })
            ->join('vehicle_brands as b', function ($join) {
                $join->on('b.id', '=', 'm.vehicle_brand_id')->on('b.user_id', '=', 'm.user_id');
            })
            ->select('f.*');
        self::constrain($query, 'f', $owner_id, $vehicle_model_id, $year, $vehicle_version_id);

        return $query;
    }

    /**
     * R3: filtra una consulta de artículos a los que sirven para el vehículo (propios o heredados).
     *
     * Port de empresa-api VehicleFitmentHelper::apply_to_articles (con la diferencia deliberada del
     * docblock de la clase); cambiar los dos juntos.
     *
     * @param EloquentBuilder|Builder $articles Consulta sobre `articles`.
     * @param int       $owner_id
     * @param int       $vehicle_model_id
     * @param int       $year
     * @param int|null  $vehicle_version_id
     * @param bool|null $share null lee la configuración del comercio.
     * @return EloquentBuilder|Builder La misma consulta, filtrada.
     */
    public static function apply_to_articles($articles, int $owner_id, int $vehicle_model_id, int $year, ?int $vehicle_version_id = null, ?bool $share = null)
    {
        $share = $share === null ? self::shares_vehicles_by_equivalence($owner_id) : $share;

        return $articles->where(function ($any) use ($owner_id, $vehicle_model_id, $year, $vehicle_version_id, $share) {
            // Compatibilidad propia que coincide (con modelo y marca del mismo dueño).
            $any->whereExists(function ($own_match) use ($owner_id, $vehicle_model_id, $year, $vehicle_version_id) {
                $own_match->selectRaw('1')->from('article_vehicle_compatibilities as f')
                    ->join('vehicle_models as m', function ($join) {
                        $join->on('m.id', '=', 'f.vehicle_model_id')->on('m.user_id', '=', 'f.user_id');
                    })
                    ->join('vehicle_brands as b', function ($join) {
                        $join->on('b.id', '=', 'm.vehicle_brand_id')->on('b.user_id', '=', 'm.user_id');
                    })
                    ->whereColumn('f.article_id', 'articles.id');
                self::constrain($own_match, 'f', $owner_id, $vehicle_model_id, $year, $vehicle_version_id);
            });

            if (!$share) {
                return;
            }

            // Sin ninguna compatibilidad propia y un equivalente directo que coincide (un solo nivel).
            $any->orWhere(function ($inherit) use ($owner_id, $vehicle_model_id, $year, $vehicle_version_id) {
                $inherit->whereNotExists(function ($own_any) use ($owner_id) {
                    $own_any->selectRaw('1')->from('article_vehicle_compatibilities as own')
                        ->where('own.user_id', $owner_id)->whereColumn('own.article_id', 'articles.id');
                })->whereExists(function ($equivalent) use ($owner_id, $vehicle_model_id, $year, $vehicle_version_id) {
                    $equivalent->selectRaw('1')->from('article_reference_codes as mine')
                        ->join('article_reference_codes as other', function ($join) {
                            $join->on('other.user_id', '=', 'mine.user_id')
                                ->on('other.normalized_code', '=', 'mine.normalized_code')
                                ->on('other.article_id', '<>', 'mine.article_id');
                        })
                        ->join('articles as eq', function ($join) use ($owner_id) {
                            $join->on('eq.id', '=', 'other.article_id')->where('eq.user_id', '=', $owner_id);
                        })
                        ->join('article_vehicle_compatibilities as f', function ($join) use ($owner_id) {
                            $join->on('f.article_id', '=', 'other.article_id')->where('f.user_id', '=', $owner_id);
                        })
                        ->join('vehicle_models as m', function ($join) {
                            $join->on('m.id', '=', 'f.vehicle_model_id')->on('m.user_id', '=', 'f.user_id');
                        })
                        ->join('vehicle_brands as b', function ($join) {
                            $join->on('b.id', '=', 'm.vehicle_brand_id')->on('b.user_id', '=', 'm.user_id');
                        })
                        ->whereNull('eq.deleted_at')
                        ->where('mine.user_id', $owner_id)
                        ->whereColumn('mine.article_id', 'articles.id');
                    self::constrain($equivalent, 'f', $owner_id, $vehicle_model_id, $year, $vehicle_version_id);
                });
            });
        });
    }

    /**
     * Ids de los artículos del comercio que sirven para el vehículo, ordenados.
     *
     * Port de empresa-api VehicleFitmentHelper::article_ids; cambiar los dos juntos.
     *
     * @param int       $owner_id
     * @param int       $vehicle_model_id
     * @param int       $year
     * @param int|null  $vehicle_version_id
     * @param bool|null $share
     * @return int[]
     */
    public static function article_ids(int $owner_id, int $vehicle_model_id, int $year, ?int $vehicle_version_id = null, ?bool $share = null): array
    {
        $query = self::apply_to_articles(
            Article::query()->where('articles.user_id', $owner_id),
            $owner_id, $vehicle_model_id, $year, $vehicle_version_id, $share
        );

        return array_map('intval', $query->orderBy('articles.id')->pluck('articles.id')->all());
    }

    /**
     * Filas propias de un artículo con nombres legibles (marca, modelo, versión).
     *
     * @param int $owner_id
     * @param int $article_id
     * @return array Objetos con brand, model, version, vehicle_model_id, vehicle_version_id, year_from, year_to, observation.
     */
    private static function own_fitments(int $owner_id, int $article_id): array
    {
        return DB::table('article_vehicle_compatibilities as f')
            ->join('vehicle_models as m', function ($join) {
                $join->on('m.id', '=', 'f.vehicle_model_id')->on('m.user_id', '=', 'f.user_id');
            })
            ->join('vehicle_brands as b', function ($join) {
                $join->on('b.id', '=', 'm.vehicle_brand_id')->on('b.user_id', '=', 'm.user_id');
            })
            ->leftJoin('vehicle_versions as v', function ($join) {
                $join->on('v.id', '=', 'f.vehicle_version_id')->on('v.user_id', '=', 'f.user_id');
            })
            ->where('f.user_id', $owner_id)->where('f.article_id', $article_id)
            ->orderBy('b.name')->orderBy('m.name')->orderBy('f.year_from')->orderBy('f.id')
            ->get([
                'b.name as brand', 'm.name as model', 'v.name as version', 'f.vehicle_model_id', 'f.vehicle_version_id',
                'f.year_from', 'f.year_to', 'f.observation',
            ])->all();
    }

    /**
     * R4 «sirve para»: las compatibilidades propias; si no tiene y la herencia está encendida, la unión de las
     * propias de sus equivalentes directos, deduplicadas por (modelo, versión, años) y marcando de dónde vienen.
     *
     * Port de empresa-api VehicleFitmentHelper::article_fitments; cambiar los dos juntos.
     *
     * @param int       $owner_id
     * @param int       $article_id
     * @param bool|null $share
     * @return array Filas {brand, model, version, year_from, year_to, observation, inherited_from_article_id|null}
     */
    public static function article_fitments(int $owner_id, int $article_id, ?bool $share = null): array
    {
        $share = $share === null ? self::shares_vehicles_by_equivalence($owner_id) : $share;
        $result = [];

        $own = self::own_fitments($owner_id, $article_id);
        if ($own !== []) {
            foreach ($own as $row) {
                $result[] = self::fitment_payload($row, null);
            }

            return $result;
        }

        if (!$share) {
            return [];
        }

        $seen = [];
        foreach (ArticleEquivalenceHelper::equivalent_article_ids($owner_id, $article_id) as $equivalent_id) {
            foreach (self::own_fitments($owner_id, $equivalent_id) as $row) {
                $key = implode('|', [$row->vehicle_model_id, $row->vehicle_version_id, $row->year_from, $row->year_to]);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $result[] = self::fitment_payload($row, $equivalent_id);
            }
        }

        return $result;
    }

    /**
     * Da forma a una fila de «sirve para».
     *
     * @param object   $row
     * @param int|null $inherited_from_article_id Artículo de donde se heredó, o null si es propia.
     * @return array
     */
    private static function fitment_payload($row, ?int $inherited_from_article_id): array
    {
        return [
            'brand' => $row->brand,
            'model' => $row->model,
            'version' => $row->version,
            'year_from' => (int) $row->year_from,
            'year_to' => (int) $row->year_to,
            'observation' => $row->observation,
            'inherited_from_article_id' => $inherited_from_article_id,
        ];
    }
}
