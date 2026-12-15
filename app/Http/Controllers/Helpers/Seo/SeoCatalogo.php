<?php

namespace App\Http\Controllers\Helpers\Seo;

use App\Article;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\ReservaStockWebHelper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recorre el catalogo publico del comercio para los textos pensados para maquinas: el catalogo
 * completo para IA (llms-full.txt) y el feed de Google Merchant Center (mision tienda-seo-ia).
 *
 * Los dos piden bots y recorren TODOS los articulos, asi que esta clase es la que cuida la
 * memoria y las consultas:
 *   - los mismos articulos que el sitemap: `filtroOnline()` + `checkStock()`, del comercio;
 *   - en tandas de 500 por id (`chunkById`), con el eager load de las relaciones que se usan y
 *     NADA mas (sin N+1: la cantidad de consultas no depende de la cantidad de articulos);
 *   - con columnas explicitas: `articles` tiene 111 columnas, entre ellas `embedding`, y traerlas
 *     todas por 5000 articulos es memoria tirada. Las columnas que una base vieja todavia no
 *     tiene (`precio_pausado`, `descripcion`, `general_description…`) se descartan cruzando la
 *     lista deseada con el esquema real, para no dar un 500 en una tienda sin actualizar.
 *
 * El precio publico NO se calcula aca: el llamador le pregunta a SeoContexto::precio(), que es
 * la regla unica (visibilidad para anonimos, precio pausado, recargo). Aca solo se deja resuelto
 * `final_price` con ArticleHelper::checkPriceTypes() por tanda, igual que SeoPaginas::listado().
 */
class SeoCatalogo
{
    /** Articulos por tanda. */
    const TANDA = 500;

    /**
     * Atributo (no persistido) con el stock disponible ya calculado por tanda cuando la reserva de
     * stock de pedidos web esta activa. SeoContexto::hayStock() lo prefiere al accesor `stock`.
     */
    const ATRIBUTO_STOCK = 'stock_disponible_seo';

    /** Segundos que se recuerda la lista de columnas de `articles` (cambia solo con una actualizacion del ERP). */
    const CACHE_DE_COLUMNAS = 3600;

    /**
     * Las columnas de `articles` que usan el catalogo y el feed. Se cruzan con las que existen en
     * la base (ver columnas()).
     */
    const COLUMNAS_DESEADAS = [
        'id', 'slug', 'name', 'user_id', 'status', 'online', 'stock', 'final_price', 'price', 'precio_pausado',
        'bar_code', 'brand_id', 'bodega_id', 'cepa_id', 'category_id', 'sub_category_id', 'condition_id',
        'provider_code', 'created_at', 'updated_at', 'descripcion', 'general_description',
        'online_store_description', 'general_description_source',
    ];

    /** @var SeoContexto */
    private $ctx;

    /** @var SeoPaginas */
    private $paginas;

    /**
     * @param  SeoContexto  $ctx  El contexto del comercio.
     */
    function __construct(SeoContexto $ctx)
    {
        $this->ctx = $ctx;
        /* Los scopes checkOnline()/checkStock() de Article leen el comercio de request()->commerce_id.
           SeoController lo deja puesto, pero SeoLlms y SeoFeedGoogle tambien se usan directo con un
           contexto (tests, comandos): se asegura aca para que el catalogo sea siempre el de ESTE comercio. */
        request()->merge(['commerce_id' => $ctx->commerce->id]);
        $this->paginas = new SeoPaginas($ctx);
    }

    /**
     * Las paginas del contexto: el catalogo reutiliza su filtro online y sus categorias.
     *
     * @return SeoPaginas
     */
    function paginas()
    {
        return $this->paginas;
    }

    /**
     * Cuantos articulos tiene el catalogo publico (los mismos que recorrer()).
     *
     * @return int
     */
    function total()
    {
        return $this->consulta()->count();
    }

    /**
     * Recorre los articulos del catalogo, de a tandas, hasta `$tope`.
     *
     * @param  callable  $por_articulo  Recibe cada \App\Article, con `brand`, `bodega`, `cepa`,
     *                                  `category`, `sub_category` y las `$relaciones_extra` cargadas,
     *                                  y `final_price` ya resuelto si el precio es publico.
     * @param  int  $tope  Maximo de articulos a entregar.
     * @param  array  $relaciones_extra  Relaciones de mas (images, condition, descriptions...).
     * @return int  Cuantos articulos entrego.
     */
    function recorrer(callable $por_articulo, $tope, array $relaciones_extra = [])
    {
        /* Cuantos se entregaron hasta ahora. */
        $entregados = 0;
        $precio_publico = $this->ctx->precioPublico();

        $query = $this->consulta()
            ->select($this->columnas())
            ->with(array_merge([
                'brand:id,name',
                'bodega:id,name',
                'cepa:id,name',
                'category:id,name',
                'sub_category:id,name,category_id',
            ], $relaciones_extra));
        if ($precio_publico) {
            $query->with('price_types');
        }

        $query->chunkById(self::TANDA, function ($articulos) use (&$entregados, $tope, $precio_publico, $por_articulo) {
            if ($precio_publico) {
                ArticleHelper::checkPriceTypes($articulos);
            }
            $this->precalcularStock($articulos);
            foreach ($articulos as $articulo) {
                if ($entregados >= $tope) {
                    return false;
                }
                $por_articulo($articulo);
                $entregados++;
            }
            return $entregados < $tope;
        });

        return $entregados;
    }

    /**
     * Con la reserva de stock de pedidos web activa, el accesor `Article::stock` hace UNA consulta
     * por articulo (ReservaStockWebHelper::stock_articulo): miles por regeneracion. Aca se calcula
     * el disponible de toda la tanda en UNA consulta con la MISMA expresion SQL que usa el accesor
     * (ReservaStockWebHelper::expresion_articulo) y se deja en ATRIBUTO_STOCK para hayStock().
     *
     * No hace nada (y el accesor sigue mandando) si la reserva esta inactiva —el accesor devuelve la
     * columna sin consultar— o si es el cliente con deposito fijo que Article::getStockAttribute()
     * resuelve aparte, para no diverger de el.
     *
     * @param  \Illuminate\Support\Collection  $articulos  La tanda, con `id` cargado.
     * @return void
     */
    private function precalcularStock($articulos)
    {
        if (!$articulos->count() || env('APP_URL') == 'https://api.golonorte.com.ar'
            || !ReservaStockWebHelper::activa($this->ctx->config)) {
            return;
        }

        /* id => disponible (null = stock sin control), con la expresion del accesor. */
        $disponibles = DB::table('articles')
            ->whereIn('id', $articulos->pluck('id')->all())
            ->select('id')
            ->selectRaw(ReservaStockWebHelper::expresion_articulo('articles', $this->ctx->commerce->id).' AS disponible')
            ->pluck('disponible', 'id');

        foreach ($articulos as $articulo) {
            $disponible = $disponibles->get($articulo->id);
            $articulo->setAttribute(self::ATRIBUTO_STOCK, is_null($disponible) ? null : (float) $disponible);
        }
    }

    /**
     * La consulta base: articulos online con stock del comercio (igual que el sitemap).
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function consulta()
    {
        return $this->paginas->filtroOnline(Article::query())->checkStock();
    }

    /**
     * Las columnas de `articles` a leer: COLUMNAS_DESEADAS que existen en la base. La lista de
     * columnas del esquema se cachea una hora (una consulta al information_schema por pedido
     * seria un gasto sin sentido).
     *
     * @return array<int, string>
     */
    private function columnas()
    {
        $existentes = Cache::remember('seo:columnas-articles', self::CACHE_DE_COLUMNAS, function () {
            return Schema::getColumnListing('articles');
        });
        return array_values(array_intersect(self::COLUMNAS_DESEADAS, $existentes));
    }
}
