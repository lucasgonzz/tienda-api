<?php

namespace App\Http\Controllers\Helpers;

/**
 * Prioridad por stock de los listados de la tienda (mision tienda-stock-primero).
 *
 * Cuando la tienda muestra los articulos sin stock, el orden global es: disponibles, despues los
 * "a consultar" y al final los agotados. Se ordena en el servidor y no en el navegador porque los
 * listados estan paginados: la pagina 2 tiene que continuar el mismo orden.
 */
class StockPrimeroHelper
{
    /** Valores del rango: menor sale primero. */
    const DISPONIBLE = 0;
    const A_CONSULTAR = 1;
    const AGOTADO = 2;

    /**
     * Hay prioridad solo si la tienda muestra los agotados y no ignora el stock. En los demas
     * casos no hay agotados que mandar al final y la consulta no se toca.
     *
     * @param  \App\OnlineConfiguration  $configuracion
     * @return bool
     */
    public static function activa($configuracion)
    {
        return $configuracion
            && $configuracion->show_articles_without_stock
            && !$configuracion->ignorar_stock;
    }

    /**
     * Antepone el rango de stock a los ordenes que la consulta ya tenga (que quedan como criterio
     * secundario) y desempata por id para que la paginacion sea estable.
     *
     * 🔴 Se ANTEPONE sobre `orders` en vez de usar `orderByRaw`: asi no depende de llamarlo antes
     * que el orden elegido o que `VehicleCompatibilityHelper::apply`. Es seguro solo porque la
     * expresion no lleva bindings `?`; si algun dia los lleva, se desalinean con los demas.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  int|string|null  $commerce_id  Comercio de la pagina. Sin el, el del request.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function ordenar($query, $commerce_id = null)
    {
        /* Comercio y configuracion, leidos igual que en Article::scopeCheckStock(). */
        $commerce = ContextoDeComercio::comercio($commerce_id ?? request()->commerce_id);
        $configuracion = $commerce->online_configuration;

        if (!self::activa($configuracion)) {
            return $query;
        }

        /* El builder base, donde viven los ordenes ya agregados. */
        $base = $query->getQuery();
        $orders = $base->orders ?: [];
        array_unshift($orders, [
            'type' => 'Raw',
            'sql'  => '('.self::expresion_rango($commerce->id, $configuracion).') ASC',
        ]);
        $base->orders = $orders;

        return $query->orderBy('articles.id', 'ASC');
    }

    /**
     * SQL, sin bindings, del rango de cada articulo. Sigue la misma regla que el cartel de la
     * tarjeta (tienda-spa mixins/articles.js) y las mismas fuentes de stock que los accessors.
     * Para un padre con variantes mandan las variantes visibles, no el stock del padre.
     *
     * @param  int  $commerce_id
     * @param  \App\OnlineConfiguration  $configuracion
     * @return string
     */
    public static function expresion_rango($commerce_id, $configuracion)
    {
        $commerce_id = (int) $commerce_id;
        /* Con la reserva de pedidos web activa, lo disponible es el fisico menos lo reservado. */
        $reserva = ReservaStockWebHelper::activa($configuracion);
        $consultas = ConsultaStockHelper::activa($configuracion);

        $stock = $reserva
            ? ReservaStockWebHelper::expresion_articulo('articles', $commerce_id)
            : self::stock_sin_reserva();
        $stock_variante = $reserva
            ? ReservaStockWebHelper::expresion_articulo('article_variants', $commerce_id, true)
            : 'article_variants.stock';

        /* Subconsulta de las variantes que el comprador puede elegir. */
        $visibles = 'SELECT 1 FROM article_variants WHERE article_variants.article_id = articles.id '
            .'AND article_variants.oculta = 0';

        /* Variantes: null cuenta como disponible, igual que en el cartel. */
        $rango_variantes = 'CASE WHEN EXISTS ('.$visibles." AND (($stock_variante) > 0 OR ($stock_variante) IS NULL)) "
            .'THEN '.self::DISPONIBLE.' ';
        if ($consultas) {
            $rango_variantes .= 'WHEN EXISTS ('.$visibles." AND ($stock_variante) = 0) THEN ".self::A_CONSULTAR.' ';
        }
        $rango_variantes .= 'ELSE '.self::AGOTADO.' END';

        /* Articulo simple: null es disponible salvo que la tienda lo trate como 0. */
        $hay_stock = "($stock) > 0";
        if (!$configuracion->stock_null_equal_0) {
            $hay_stock .= " OR ($stock) IS NULL";
        }
        $rango_simple = "CASE WHEN $hay_stock THEN ".self::DISPONIBLE.' ';
        if ($consultas) {
            $rango_simple .= "WHEN ($stock) = 0 THEN ".self::A_CONSULTAR.' ';
        }
        $rango_simple .= 'ELSE '.self::AGOTADO.' END';

        return 'CASE WHEN EXISTS (SELECT 1 FROM article_variants WHERE article_variants.article_id = articles.id) '
            ."THEN $rango_variantes ELSE $rango_simple END";
    }

    /**
     * Columna de stock de un articulo cuando no hay reserva. golonorte publica el stock del
     * deposito 1 si existe la fila (mismo caso especial que Article::getStockAttribute).
     *
     * @return string
     */
    private static function stock_sin_reserva()
    {
        if (env('APP_URL') !== 'https://api.golonorte.com.ar') {
            return 'articles.stock';
        }

        /* Fila del deposito 1 del articulo evaluado. */
        $deposito = 'FROM address_article aa WHERE aa.article_id = articles.id AND aa.address_id = 1';

        return "CASE WHEN EXISTS (SELECT 1 $deposito) "
            ."THEN (SELECT aa.amount $deposito LIMIT 1) "
            .'ELSE articles.stock END';
    }
}
