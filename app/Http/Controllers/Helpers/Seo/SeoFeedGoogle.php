<?php

namespace App\Http\Controllers\Helpers\Seo;

/**
 * El feed de productos para Google Merchant Center: `/feed/google.xml` (mision tienda-seo-ia,
 * 15/12/2026). RSS 2.0 con el espacio de nombres `g:` de Google.
 *
 * Con este feed cargado por URL en Merchant Center los productos de la tienda salen gratis en
 * Google Shopping, que alimenta las respuestas de Gemini y los AI Overviews a "donde compro X".
 * El alta en Merchant Center la hace el comercio; esto solo publica el feed.
 *
 * Reglas:
 *   - Entran los productos del catalogo publico (SeoCatalogo) que tengan precio publico (Merchant
 *     exige precio: sin precio publico el feed sale vacio pero valido) e imagen absoluta propia.
 *   - El precio sale de SeoContexto::precio(), la misma regla de las fichas y del JSON-LD.
 *   - Sin sitio conocido no hay URLs absolutas y el feed sale sin productos.
 *   - Todo el texto va escapado como XML y sin caracteres de control (un solo caracter invalido
 *     haria que Google rechace el feed entero).
 */
class SeoFeedGoogle
{
    /** Items maximos del feed. */
    const TOPE_DE_ITEMS = 10000;

    /** Largo maximo del titulo de un item (limite de Merchant). */
    const LARGO_DE_TITULO = 150;

    /** Largo maximo de la descripcion de un item (limite de Merchant). */
    const LARGO_DE_DESCRIPCION = 5000;

    /** Imagenes adicionales por item (limite de Merchant). */
    const IMAGENES_ADICIONALES = 10;

    /** @var SeoContexto */
    private $ctx;

    /** @var SeoCatalogo */
    private $catalogo;

    /**
     * @param  SeoContexto  $ctx  El contexto del comercio (sitio, configuracion y reglas de precio).
     */
    function __construct(SeoContexto $ctx)
    {
        $this->ctx = $ctx;
        $this->catalogo = new SeoCatalogo($ctx);
    }

    /**
     * El XML completo del feed.
     *
     * @param  int  $tope  Maximo de items. Si hay mas productos el feed corta ahi (el sitemap sigue teniendo todo).
     * @return string
     */
    function generar($tope = self::TOPE_DE_ITEMS)
    {
        $ctx = $this->ctx;
        $nombre = SeoContexto::textoPlano($ctx->nombre);

        /* Los <item> ya armados. Un feed sin items (sin precio publico o sin productos) lleva un
           <g:item_count>0</g:item_count> en el canal: asi el prefijo g: queda USADO y los lectores
           que solo reconocen los espacios de nombres en uso (SimpleXML::getNamespaces) lo ven. */
        $items = [];
        if ($ctx->sitio !== '' && $ctx->precioPublico()) {
            $this->catalogo->recorrer(function ($articulo) use (&$items) {
                $item = $this->item($articulo);
                if (!is_null($item)) {
                    $items[] = $item;
                }
            }, (int) $tope, ['images:id,hosting_url,imageable_id,imageable_type', 'condition:id,name', 'descriptions:id,title,content,article_id']);
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>'."\n"
            .'<title>'.self::xml($nombre).'</title>'
            .'<link>'.self::xml($ctx->url('/')).'</link>'
            .'<description>'.self::xml('Productos de '.$nombre).'</description>'."\n"
            .(count($items) ? implode('', $items) : '<g:item_count>0</g:item_count>'."\n")
            .'</channel></rss>'."\n";
    }

    /**
     * El <item> de un articulo, o null si no puede ir al feed (sin precio publico o sin imagen).
     *
     * @param  \App\Article  $articulo  Con brand, bodega, category, sub_category, images, condition y descriptions.
     * @return string|null
     */
    private function item($articulo)
    {
        $ctx = $this->ctx;

        $precio = $ctx->precio($articulo);
        $imagenes = $ctx->imagenes($articulo);
        if (is_null($precio) || !count($imagenes)) {
            return null;
        }

        /* Titulo: "Tipo Titulo" si viene todo en mayusculas, recortado al limite de Merchant. */
        $titulo = mb_substr(SeoContexto::textoPlano(SeoProducto::tituloParaFeed($articulo->name)), 0, self::LARGO_DE_TITULO, 'UTF-8');

        /* Descripcion: el texto de la ficha en texto plano, o la generica con localidad. */
        $texto = SeoContexto::textoPlano(SeoProducto::textoLargo($articulo));
        $descripcion = $texto !== ''
            ? SeoContexto::cortar($texto, self::LARGO_DE_DESCRIPCION, self::LARGO_DE_DESCRIPCION - 5)
            : $this->catalogo->paginas()->descripcionGenerica(SeoContexto::textoPlano($articulo->name), null);

        $xml = '<item>'
            .'<g:id>'.self::xml($articulo->id).'</g:id>'
            .'<title>'.self::xml($titulo).'</title>'
            .'<description>'.self::xml($descripcion).'</description>'
            .'<link>'.self::xml(SeoSitemap::uriAscii(SeoPaginas::urlFicha($ctx, $articulo))).'</link>'
            .'<g:image_link>'.self::xml(SeoSitemap::uriAscii($imagenes[0])).'</g:image_link>';
        foreach (array_slice($imagenes, 1, self::IMAGENES_ADICIONALES) as $adicional) {
            $xml .= '<g:additional_image_link>'.self::xml(SeoSitemap::uriAscii($adicional)).'</g:additional_image_link>';
        }
        $xml .= '<g:availability>'.($ctx->hayStock($articulo) ? 'in_stock' : 'out_of_stock').'</g:availability>'
            .'<g:price>'.number_format($precio, 2, '.', '').' ARS</g:price>'
            .'<g:condition>'.SeoProducto::condicion($articulo).'</g:condition>';

        $marca = SeoProducto::marca($articulo);
        $gtin = SeoProducto::gtin($articulo->bar_code);
        if (!is_null($marca)) {
            $xml .= '<g:brand>'.self::xml($marca).'</g:brand>';
        }
        if (!is_null($gtin)) {
            $xml .= '<g:gtin>'.self::xml($gtin).'</g:gtin>';
        }
        /* Sin marca ni GTIN Merchant no puede identificar el producto: se lo declara para que no lo rechace. */
        if (is_null($marca) && is_null($gtin)) {
            $xml .= '<g:identifier_exists>no</g:identifier_exists>';
        }
        $tipo = SeoProducto::categoriaTexto($articulo);
        if (!is_null($tipo)) {
            $xml .= '<g:product_type>'.self::xml($tipo).'</g:product_type>';
        }

        return $xml.'</item>'."\n";
    }

    /**
     * Texto seguro para XML: sin caracteres de control no permitidos y con las entidades escapadas.
     * ENT_SUBSTITUTE cambia un byte UTF-8 invalido por U+FFFD: sin el, htmlspecialchars devuelve ''
     * y el campo (titulo, descripcion) saldria vacio.
     *
     * @param  mixed  $texto
     * @return string
     */
    private static function xml($texto)
    {
        $texto = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $texto);
        return htmlspecialchars($texto, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
