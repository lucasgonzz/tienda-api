<?php

namespace App;

use App\Http\Controllers\Helpers\ArticlePriceRangeHelper;
use App\Http\Controllers\Helpers\CatalogoPorListaHelper;
use App\Http\Controllers\Helpers\ConsultaStockHelper;
use App\Http\Controllers\Helpers\ContextoDeComercio;
use App\Http\Controllers\Helpers\DescripcionPorCanalHelper;
use App\Http\Controllers\Helpers\ReservaStockWebHelper;
use App\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\SoftDeletes;

class Article extends Model
{
    use HasFactory;
    use SoftDeletes;
    use \Conner\Likeable\Likeable;
    
    protected $guarded = [];

    private static ?bool $hay_portada_en_imagenes = null;

    protected static function booted()
    {
        static::retrieved(function ($articulo) {
            ReservaStockWebHelper::registrar_articulo($articulo);
        });
    }


    /**
     * Eager load de relaciones habituales para listados y detalle de artículos en tienda.
     * Incluye price_types para que checkPriceTypes pueda leer pivot->final_price.
     *
     * `article_price_ranges` se suma detrás de su guarda de esquema (misión
     * combos-y-rangos-de-precio, 16/9/2026): la tabla la crea `empresa-api` y este scope está en
     * el camino de TODOS los listados, así que sin tabla el eager load no sería una sección vacía
     * sino la tienda entera en 500. Ver `ArticlePriceRangeHelper::hay_tabla()`.
     */
    function scopeWithAll($query) {
        $query->with('discounts', 'images', 'descriptions', 'condition', 'sizes', 'colors', 'brand', 'iva', 'article_properties.article_property_values', 'article_properties.article_property_type', 'article_variants.article_property_values.article_property_type', 'bodega', 'cepa', 'price_types');

        if (ArticlePriceRangeHelper::hay_tabla()) {
            $query->with('article_price_ranges');
        }
    }
    
    protected $casts = [
        'stock' => 'integer',
    ];

    /**
     * Publica `description_html` (la descripción por canal ya resuelta, una sola vez) y saca las columnas crudas de
     * canal y las privadas (respaldo y Mercado Libre). Sólo mira los atributos cargados: con un esquema sin las
     * columnas nuevas no agrega nada y la serialización queda como siempre.
     */
    public function attributesToArray()
    {
        $atributos = parent::attributesToArray();
        $descripcion = DescripcionPorCanalHelper::resolver($this->attributes);

        foreach (DescripcionPorCanalHelper::COLUMNAS_OCULTAS as $columna) {
            unset($atributos[$columna]);
        }

        if (!is_null($descripcion)) {
            $atributos['description_html'] = $descripcion;
        }

        return $atributos;
    }

    
    function addresses() {
        return $this->belongsToMany(Address::class)->withPivot('amount');
    }
    
    public function getStockAttribute()
    {

        if (env('APP_URL') == 'https://api.golonorte.com.ar') {

            $address_id = 1;
            $article_address = $this->addresses()
                ->where('address_id', $address_id)
                ->first();

            if ($article_address) {
                return ReservaStockWebHelper::stock_articulo($this->id, $this->attributes['user_id'] ?? null, (float) $article_address->pivot->amount);
            }

        } 

        return ReservaStockWebHelper::stock_articulo($this->id, $this->attributes['user_id'] ?? null, $this->attributes['stock'] ?? null);
    }

    function scopeCheckOnline($query) {
        $commerce = ContextoDeComercio::comercio(request()->commerce_id);
        $query->where('status', 'active')
                ->where('online', 1);
        if (!$commerce->online_configuration->show_articles_without_images) {
            $query = $query->whereHas('images');
        }
        $query = $query->with(['questions' => function($sub_query) {
                            $sub_query->whereHas('answer')
                                    ->with('answer');
                        }]);

        /* El catalogo por lista de precios (mision catalogo-por-lista-tienda, 5/10/2026): el
           comprador cuya lista es restringida ve solo los articulos habilitados para ella.
           Colgarlo aca cubre de una todo lo que ya pasa por checkOnline(): la home, la busqueda,
           los similares, las ofertas personalizadas, las recomendaciones, las marcas, el SEO y
           los nombres del buscador. Sin lista restringida no toca la consulta. */
        $query->visibleParaLaLista($commerce->id);
    }

    /**
     * Solo los articulos que el comprador de esta sesion puede ver segun su lista de precios. La
     * decision vive entera en `CatalogoPorListaHelper::restringir()` (ver su docblock): este scope
     * es solo la forma comoda de pedirla desde una consulta.
     *
     * Va por separado de `checkOnline()` porque hay caminos que NO pasan por ahi y tambien tienen que
     * respetar la lista: la ficha por slug, los favoritos y la seleccion especial
     * (`ArticleController`). En esos caminos se agrega SOLO esta restriccion; lo que `checkOnline()`
     * filtra de mas (online, status, imagenes) no se les suma, porque no es parte de este pedido.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  int|string|null  $commerce_id  Comercio de la pagina. Sin el, el del request.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    function scopeVisibleParaLaLista($query, $commerce_id = null) {
        return CatalogoPorListaHelper::restringir($query, $commerce_id);
    }

    /**
        * @param Eloquent Builder $query
        * 
        * @param Searchable Columns
    */
    function scopeCheckStock($query) {
        $commerce = ContextoDeComercio::comercio(request()->commerce_id);

        // ignorar_stock hace que TODA la tienda se comporte, para todo articulo, como ya se
        // comporta hoy un articulo con stock null: nunca se filtra por stock, sin importar
        // show_articles_without_stock (que es una configuracion distinta y anterior: decide
        // si un articulo YA CALCULADO como agotado se oculta o se muestra con badge -- este
        // flag va un paso antes, y hace que nada se calcule como agotado).
        if ($commerce->online_configuration->ignorar_stock) {
            return $query;
        }

        $show_without_stock = $commerce->online_configuration->show_articles_without_stock;
        $stock_null_equal_0 = $commerce->online_configuration->stock_null_equal_0;

        if (!$show_without_stock) {
            $consultas = ConsultaStockHelper::activa($commerce->online_configuration);
            $stock = ReservaStockWebHelper::activa($commerce->online_configuration)
                ? ReservaStockWebHelper::expresion_articulo('articles', $commerce->id) : 'stock';
            $stock_variante = ReservaStockWebHelper::activa($commerce->online_configuration)
                ? ReservaStockWebHelper::expresion_articulo('article_variants', $commerce->id, true) : 'article_variants.stock';
            $query->where(function ($sub_query) use ($stock_null_equal_0, $consultas, $stock, $stock_variante) {
                $sub_query->whereRaw('('.$stock.') > 0');
                if (!$stock_null_equal_0) {
                    $sub_query->orWhereRaw('('.$stock.') IS NULL');
                }
                if ($consultas) {
                    $sub_query->orWhereRaw('('.$stock.') = 0')
                        ->orWhereHas('article_variants', function ($variantes) use ($stock_variante) {
                            $variantes->whereRaw('('.$stock_variante.') = 0')->where('article_variants.oculta', false);
                        });
                }
            });
        }
        return $query;
    }
    
    /**
     * Pone primero los articulos con stock cuando la tienda muestra los agotados. La logica vive
     * en `StockPrimeroHelper::ordenar()`; sin esa configuracion la consulta queda intacta.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  int|string|null  $commerce_id  Comercio de la pagina. Sin el, el del request.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    function scopeStockPrimero($query, $commerce_id = null) {
        return \App\Http\Controllers\Helpers\StockPrimeroHelper::ordenar($query, $commerce_id);
    }

    function bodega() {
        return $this->belongsTo(Bodega::class);
    }
    
    function cepa() {
        return $this->belongsTo(Cepa::class);
    }

    function price_types() {
        return $this->belongsToMany(PriceType::class)->withPivot('percentage', 'price', 'final_price');
    }

    /**
     * Tramos de precio por cantidad de ESTE artículo ("comprando 10 o más, $X").
     * Los carga el ABM del ERP; la tienda solo los lee. El matcheo lo resuelve
     * `ArticlePriceRangeHelper`, nunca a mano.
     */
    function article_price_ranges() {
        return $this->hasMany('App\ArticlePriceRange')->orderBy('id', 'ASC');
    }

    function article_properties() {
        return $this->hasMany(ArticleProperty::class);
    }

    function article_variants() {
        return $this->hasMany(ArticleVariant::class);
    }

    function views() {
        return $this->morphMany('App\View', 'viewable');
    }

    function discounts() {
        return $this->hasMany('App\ArticleDiscount');
    }

    function descriptions() {
        return $this->hasMany('App\Description');
    }

    function brand() {
        return $this->belongsTo('App\Brand');
    }

    function sizes() {
        return $this->belongsToMany('App\Size');
    }

    function tags() {
        return $this->belongsToMany('App\Tag');
    }

    function colors() {
        return $this->belongsToMany('App\Color');
    }

    function condition() {
        return $this->belongsTo('App\Condition');
    }

    public function user() {
        return $this->belongsTo('App\User');
    }

    public function category() {
        return $this->belongsTo('App\Category');
    }

    public function marker() {
        return $this->hasOne('App\Marker');
    }

    function images() {
        $imagenes = $this->morphMany('App\Image', 'imageable');
        $conexion = $this->getConnection();

        // El ERP agrega la columna por separado. Una tienda nueva también tiene que leer bases anteriores.
        if (app()->runningInConsole()) {
            $hay_portada = $conexion->getSchemaBuilder()->hasColumn('images', 'first');
        } else {
            $hay_portada = self::$hay_portada_en_imagenes ??= $conexion->getSchemaBuilder()->hasColumn('images', 'first');
        }

        if ($hay_portada) {
            $columna = $conexion->getQueryGrammar()->wrap('images.first');
            $imagenes->orderByRaw('CASE WHEN ' . $columna . ' = 1 THEN 0 ELSE 1 END');
        }

        // La ficha, el catálogo y el SEO toman la primera posición como portada.
        return $imagenes->orderBy('images.id');
    }

    public function sub_user() {
        return $this->belongsTo('App\User', 'sub_user_id');
    }

    public function sub_category() {
        return $this->belongsTo('App\SubCategory');
    }

    public function sales() {
        return $this->belongsToMany('App\Sale')->latest();
    }

    public function specialPrices() {
        return $this->belongsToMany('App\SpecialPrice')->withPivot('price');
    }
    
    public function providers(){
        return $this->belongsToMany('App\Provider')
                                                    ->withPivot('amount', 'cost', 'price')
                                                    ->withTimestamps()
                                                    ->orderBy('id', 'DESC');
    }

    public function questions() {
        return $this->hasMany('App\Question');
    }

    function iva() {
        return $this->belongsTo('App\Iva');
    }
}
