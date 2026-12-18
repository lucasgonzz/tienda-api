<?php

namespace App\Http\Controllers\Helpers\Seo;

use App\PromocionVinoteca;
use Carbon\Carbon;

/**
 * Los textos en markdown para asistentes de IA (mision tienda-seo-ia, 15/12/2026): la guia
 * `/llms.txt` y el catalogo completo `/llms-full.txt`.
 *
 * Un agente que visita la tienda (ChatGPT-User, Perplexity-User, Claude-User) no ejecuta
 * JavaScript: antes de esto, `/llms.txt` devolvia el index.html de la SPA. Aca se arma, desde la
 * API, un resumen del comercio (que es, donde esta, como se compra) y, aparte, todos los
 * productos con su precio, para que una IA pueda responder "donde compro tal vino en Cordoba".
 *
 * Reglas:
 *   - El precio sale SOLO de SeoContexto::precio() (la regla del JSON-LD de la ficha): con precios
 *     solo para registrados, con la extension de rangos o con el precio pausado no hay importe y
 *     el texto lo dice.
 *   - Los datos opcionales (telefono, redes, direccion...) se omiten enteros si no existen: nunca
 *     una linea vacia ni un valor inventado.
 *   - Markdown seguro: los nombres de los comercios y productos los carga el comercio, asi que en
 *     el texto de un link se escapan `\`, `[` y `]`, y de la URL salen los parentesis.
 *   - Se instancia con el contexto, como SeoSitemap; el tope de productos es argumento.
 */
class SeoLlms
{
    /** Productos que entran en llms-full (memoria del hosting compartido). */
    const TOPE_DE_PRODUCTOS = 5000;

    /** Categorias que se nombran en la presentacion de llms.txt. */
    const CATEGORIAS_EN_LA_PRESENTACION = 5;

    /** Promociones que entran en llms-full. */
    const TOPE_DE_PROMOCIONES = 500;

    /** Titulo del grupo para lo que no tiene categoria (o esta en la que la tienda esconde). */
    const OTROS_PRODUCTOS = 'Otros productos';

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
     * La guia `/llms.txt`: que es la tienda, datos de contacto, como comprar, categorias y los
     * links al catalogo completo y al sitemap.
     *
     * @return string
     */
    function indice()
    {
        $ctx = $this->ctx;
        $nombre = SeoContexto::textoPlano($ctx->nombre);
        $localidad = $ctx->localidad();
        $categorias = $this->catalogo->paginas()->categoriasConArticulos();
        $total = $this->catalogo->total();

        /* Presentacion: una frase con el comercio, la localidad y las categorias con mas productos. */
        $presentacion = 'Tienda online de '.$nombre.($localidad !== '' ? ' en '.$localidad : '').'.';
        $principales = $categorias->sortByDesc('articulos_online')->take(self::CATEGORIAS_EN_LA_PRESENTACION)->pluck('name')->all();
        if (count($principales)) {
            $presentacion .= ' '.SeoContexto::textoPlano(implode(', ', $principales)).'.';
        }

        $renglones = ['# '.$nombre, '', '> '.$presentacion, '', $this->leyendaDePrecios()];
        $meta = SeoContexto::textoPlano($ctx->config->meta_description);
        if ($meta !== '') {
            $renglones[] = $meta;
        }

        /* Datos del comercio: cada uno solo si existe. */
        $renglones[] = '';
        $renglones[] = '## Datos del comercio';
        if ($ctx->sitio !== '') {
            $renglones[] = '- Sitio: '.$ctx->url('/');
        }
        $datos = [
            'Dirección'  => SeoPaginas::direccionEnTexto($ctx),
            'Localidad'  => $localidad,
            'Teléfono'   => SeoContexto::textoPlano($ctx->commerce->phone),
            'WhatsApp'   => SeoContexto::textoPlano($ctx->config->whatsapp_consultations_phone),
        ];
        foreach ($datos as $etiqueta => $valor) {
            if ($valor !== '') {
                $renglones[] = '- '.$etiqueta.': '.$valor;
            }
        }
        $mail = trim((string) $ctx->commerce->email);
        if ($mail !== '' && filter_var($mail, FILTER_VALIDATE_EMAIL)) {
            $renglones[] = '- Mail: '.$mail;
        }
        $nombres_de_redes = ['instagram' => 'Instagram', 'facebook' => 'Facebook'];
        foreach ($ctx->redes() as $red => $url) {
            $renglones[] = '- '.$nombres_de_redes[$red].': '.$url;
        }

        /* Como comprar: el link a la tienda y las condiciones de entrega configuradas. */
        $renglones[] = '';
        $renglones[] = '## Cómo comprar';
        $renglones[] = '- Comprá online en '.($ctx->sitio !== '' ? $ctx->url('/') : 'la tienda online');
        foreach ($ctx->entregas() as $entrega) {
            $renglones[] = '- '.SeoContexto::textoPlano($entrega);
        }

        /* Categorias con su cantidad de productos. */
        if ($categorias->count()) {
            $renglones[] = '';
            $renglones[] = '## Categorías';
            foreach ($categorias as $categoria) {
                $url = $ctx->url(SeoContexto::path(['inicio', SeoContexto::slugRuta($categoria->name)]));
                $cantidad = (int) $categoria->articulos_online;
                $renglones[] = '- '.self::enlace($categoria->name, $url).': '.$cantidad.' '.($cantidad === 1 ? 'producto' : 'productos');
            }
        }

        $renglones[] = '';
        $renglones[] = '## Catálogo';
        $renglones[] = '- '.self::enlace('Catálogo completo'.($ctx->precioPublico() ? ' con precios' : ''), $ctx->url('/llms-full.txt'))
            .': '.$total.' '.($total === 1 ? 'producto' : 'productos');
        $renglones[] = '- '.self::enlace('Mapa del sitio', $ctx->url('/sitemap.xml'));

        $renglones[] = '';
        $renglones[] = '## Optional';
        $renglones[] = '- '.self::enlace('Quiénes somos', $ctx->url('/quienes-somos'));
        $renglones[] = '- '.self::enlace('Contacto', $ctx->url('/contacto'));
        $renglones[] = '- '.self::enlace('Política de devoluciones y cambios', $ctx->url('/politica-de-devoluciones'));
        $renglones[] = '- '.self::enlace('Términos y condiciones', $ctx->url('/terminos-y-condiciones'));
        $renglones[] = '- '.self::enlace('Política de privacidad', $ctx->url('/politica-de-privacidad'));

        return implode("\n", $renglones)."\n";
    }

    /**
     * El catalogo completo `/llms-full.txt`: todos los productos (hasta `$tope`) agrupados por
     * categoria y subcategoria, con precio, disponibilidad y atributos de vino, mas las
     * promociones.
     *
     * @param  int  $tope  Maximo de productos a listar. Si hay mas, lo dice en la ultima linea.
     * @return string
     */
    function catalogoCompleto($tope = self::TOPE_DE_PRODUCTOS)
    {
        $ctx = $this->ctx;
        $nombre = SeoContexto::textoPlano($ctx->nombre);
        $localidad = $ctx->localidad();
        $total = $this->catalogo->total();

        /* Productos agrupados: [categoria => [subcategoria ('' = sin) => [[nombre, linea], ...]]]. */
        $grupos = [];
        $this->catalogo->recorrer(function ($articulo) use (&$grupos) {
            $categoria = self::OTROS_PRODUCTOS;
            $subcategoria = '';
            if (!is_null($articulo->category) && $articulo->category->name !== SeoPaginas::CATEGORIA_EXCLUIDA && trim((string) $articulo->category->name) !== '') {
                $categoria = SeoContexto::textoPlano($articulo->category->name);
                if (!is_null($articulo->sub_category) && $articulo->sub_category->category_id == $articulo->category->id) {
                    $subcategoria = SeoContexto::textoPlano($articulo->sub_category->name);
                }
            }
            $nombre_plano = SeoContexto::textoPlano($articulo->name);
            $grupos[$categoria][$subcategoria][] = [$nombre_plano, $this->lineaDeProducto($articulo, $nombre_plano)];
        }, (int) $tope);

        $cantidad_de_productos = $total === 1 ? 'producto' : 'productos';
        $cabecera = '> '.$total.' '.$cantidad_de_productos.' publicados en '.($ctx->sitio !== '' ? $ctx->url('/') : 'la tienda online')
            .($localidad !== '' ? ' ('.$localidad.')' : '')
            .'. Actualizado el '.Carbon::now('America/Argentina/Buenos_Aires')->format('d/m/Y H:i').' (hora de Argentina).';
        $leyenda = $ctx->precioPublico()
            ? 'Precios en pesos argentinos (ARS); el precio vigente es el de cada ficha.'
            : $this->leyendaDePrecios();

        $renglones = ['# '.$nombre.' — catálogo completo', '', $cabecera, '', $leyenda];

        /* Categorias por nombre; "Otros productos" siempre al final. */
        $nombres = array_keys($grupos);
        usort($nombres, function ($a, $b) {
            if ($a === self::OTROS_PRODUCTOS || $b === self::OTROS_PRODUCTOS) {
                return ($a === self::OTROS_PRODUCTOS) <=> ($b === self::OTROS_PRODUCTOS);
            }
            return strcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8'));
        });
        foreach ($nombres as $categoria) {
            $renglones[] = '';
            $renglones[] = '## '.$categoria;
            $subcategorias = array_keys($grupos[$categoria]);
            /* Los productos sin subcategoria ('') van primero, y despues cada subcategoria por nombre. */
            usort($subcategorias, function ($a, $b) {
                return strcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8'));
            });
            foreach ($subcategorias as $subcategoria) {
                if ($subcategoria !== '') {
                    $renglones[] = '';
                    $renglones[] = '### '.$subcategoria;
                }
                $productos = $grupos[$categoria][$subcategoria];
                usort($productos, function ($a, $b) {
                    return strcmp(mb_strtolower($a[0], 'UTF-8'), mb_strtolower($b[0], 'UTF-8'));
                });
                foreach ($productos as $producto) {
                    $renglones[] = $producto[1];
                }
            }
        }

        $promociones = $this->lineasDePromociones();
        if (count($promociones)) {
            $renglones[] = '';
            $renglones[] = '## Promociones';
            $renglones = array_merge($renglones, $promociones);
        }

        /* Si el catalogo es mas grande que el tope, se dice con el total y a donde ir por el resto. */
        if ($total > (int) $tope) {
            $renglones[] = '';
            $renglones[] = '> Se muestran '.(int) $tope.' de '.$total.' productos.'
                .($ctx->sitio !== '' ? ' El resto está en '.$ctx->url('/sitemap.xml') : '');
        }

        return implode("\n", $renglones)."\n";
    }

    /**
     * La linea de un producto: `- [nombre](url) — $ 94.000 · Disponible · Marca: X · Bodega: Y · Cepa: Z · Código: gtin`.
     * El precio solo si es publico (SeoContexto::precio()); marca, bodega, cepa y codigo solo si existen.
     *
     * @param  \App\Article  $articulo  Con brand, bodega, cepa y el precio ya resuelto.
     * @param  string  $nombre  El nombre ya en texto plano.
     * @return string
     */
    private function lineaDeProducto($articulo, $nombre)
    {
        $ctx = $this->ctx;
        $partes = [];

        $precio = $ctx->precio($articulo);
        if (!is_null($precio)) {
            $partes[] = SeoContexto::formatearPrecio($precio);
        }
        $partes[] = $ctx->hayStock($articulo) ? 'Disponible' : 'Sin stock';

        if (!is_null($articulo->brand) && trim((string) $articulo->brand->name) !== '') {
            $partes[] = 'Marca: '.SeoContexto::textoPlano($articulo->brand->name);
        }
        foreach (SeoProducto::propiedades($articulo) as $propiedad) {
            $partes[] = $propiedad[0].': '.SeoContexto::textoPlano($propiedad[1]);
        }
        $gtin = SeoProducto::gtin($articulo->bar_code);
        if (!is_null($gtin)) {
            $partes[] = 'Código: '.$gtin;
        }

        return '- '.self::enlace($nombre, SeoPaginas::urlFicha($ctx, $articulo)).' — '.implode(' · ', $partes);
    }

    /**
     * Las lineas de las promociones online del comercio (combos): nombre, link y precio si es publico.
     * Las que no tienen slug no tienen ficha y no entran.
     *
     * @return array<int, string>
     */
    private function lineasDePromociones()
    {
        $ctx = $this->ctx;
        $promociones = PromocionVinoteca::where('user_id', $ctx->commerce->id)
            ->where('online', 1)
            ->select('id', 'name', 'slug', 'user_id', 'final_price', 'stock')
            ->orderBy('name', 'ASC')
            ->limit(self::TOPE_DE_PROMOCIONES)
            ->get();

        $lineas = [];
        foreach ($promociones as $promocion) {
            if (trim((string) $promocion->slug) === '') {
                continue;
            }
            $linea = '- '.self::enlace(SeoContexto::textoPlano($promocion->name), SeoPaginas::urlFicha($ctx, $promocion));
            $precio = $ctx->precio($promocion);
            if (!is_null($precio)) {
                $linea .= ' — '.SeoContexto::formatearPrecio($precio);
            }
            $lineas[] = $linea;
        }
        return $lineas;
    }

    /**
     * La frase sobre los precios: si un visitante sin sesion los ve o no.
     *
     * @return string
     */
    private function leyendaDePrecios()
    {
        return $this->ctx->precioPublico()
            ? 'Precios en pesos argentinos (ARS), publicados en la tienda.'
            : 'Los precios se ven en la tienda al iniciar sesión.';
    }

    /**
     * Un link markdown seguro: en el texto se escapan `\`, `[` y `]`, y de la URL salen los
     * parentesis (como %28 y %29), que cortarian el link.
     *
     * @param  string  $texto
     * @param  string  $url
     * @return string
     */
    static function enlace($texto, $url)
    {
        $texto = str_replace(['\\', '[', ']'], ['\\\\', '\\[', '\\]'], SeoContexto::textoPlano($texto));
        $url = str_replace(['(', ')'], ['%28', '%29'], $url);
        return '['.$texto.']('.$url.')';
    }
}
