<?php

namespace App\Http\Controllers\Helpers\Seo;

use App\Http\Controllers\Helpers\DescripcionPorCanalHelper;
use Illuminate\Support\Str;

/**
 * Lo que la capa SEO publica de UN articulo, en funciones estaticas y sin estado (mision
 * tienda-seo-ia, 15/12/2026).
 *
 * Lo comparten la ficha (JSON-LD Product), el catalogo para IA (llms-full) y el feed de Google
 * Merchant Center: una sola regla de marca, GTIN, categoria, condicion y texto, para que los tres
 * digan lo mismo del mismo producto. Antes estas reglas vivian dentro de SeoPaginas (que ya tiene
 * mas de mil lineas): aca se separan sin cambiar ningun comportamiento existente.
 *
 * Todas las funciones leen RELACIONES YA CARGADAS (brand, bodega, cepa, category, sub_category,
 * condition, descriptions): quien las llama tiene que hacer el eager load. Si no lo hace, Eloquent
 * las carga perezosamente (una consulta por articulo) — por eso SeoCatalogo y la ficha las piden
 * siempre con `with()`.
 */
class SeoProducto
{
    /**
     * Prefijos de uso interno de GS1 que no son productos de venta: en 13 digitos el `2`
     * (peso variable / uso en tienda), en 12 el `2` y el `4` (UPC de uso interno / cupones) y en
     * 8 el `0` y el `2` (EAN-8 reservados). Un codigo asi lo inventa el comercio: Google lo
     * rechazaria como GTIN.
     */
    const PREFIJOS_INTERNOS = [13 => ['2'], 12 => ['2', '4'], 8 => ['0', '2']];

    /** Largos validos de un GTIN (EAN-8, UPC-A, EAN-13 y GTIN-14). */
    const LARGOS_DE_GTIN = [8, 12, 13, 14];

    /**
     * La marca que se publica: `brand.name`; si el articulo no tiene marca, la bodega (un vino
     * se identifica por su bodega: Truvari no carga marca, carga bodega).
     *
     * @param  \App\Article  $articulo  Con `brand` y `bodega` cargadas.
     * @return string|null  null si no hay ninguna de las dos.
     */
    static function marca($articulo)
    {
        foreach ([$articulo->brand, $articulo->bodega] as $origen) {
            if (!is_null($origen) && trim((string) $origen->name) !== '') {
                return trim((string) $origen->name);
            }
        }
        return null;
    }

    /**
     * El GTIN del articulo si el codigo cargado lo es de verdad: solo digitos, 8/12/13/14 de
     * largo, digito verificador correcto y sin prefijo de uso interno (ver PREFIJOS_INTERNOS).
     *
     * @param  string|null  $codigo  `articles.bar_code`, crudo.
     * @return string|null  El codigo sin espacios en los bordes, o null si no es un GTIN.
     */
    static function gtin($codigo)
    {
        if (!is_string($codigo)) {
            return null;
        }
        $codigo = trim($codigo);
        if (!preg_match('/^[0-9]+$/', $codigo)) {
            return null;
        }

        /* Largo permitido. */
        $largo = strlen($codigo);
        if (!in_array($largo, self::LARGOS_DE_GTIN, true)) {
            return null;
        }

        /* Prefijo de uso interno. */
        if (isset(self::PREFIJOS_INTERNOS[$largo]) && in_array($codigo[0], self::PREFIJOS_INTERNOS[$largo], true)) {
            return null;
        }

        /* Digito verificador GS1: de derecha a izquierda (sin contar el verificador) se pondera
           3, 1, 3, 1... y el verificador completa hasta el multiplo de 10 siguiente. */
        $suma = 0;
        $ponderacion = 3;
        for ($i = $largo - 2; $i >= 0; $i--) {
            $suma += ((int) $codigo[$i]) * $ponderacion;
            $ponderacion = ($ponderacion === 3) ? 1 : 3;
        }
        $verificador = (10 - ($suma % 10)) % 10;
        if ($verificador !== (int) $codigo[$largo - 1]) {
            return null;
        }

        return $codigo;
    }

    /**
     * "Categoria > Subcategoria" para `category` del Product y `g:product_type` del feed. La
     * categoria que la tienda esconde (SeoPaginas::CATEGORIA_EXCLUIDA) no se publica, y la
     * subcategoria solo si es de la categoria del articulo (mismo criterio que las migas).
     *
     * @param  \App\Article  $articulo  Con `category` y `sub_category` cargadas.
     * @return string|null  null si el articulo no tiene categoria publicable.
     */
    static function categoriaTexto($articulo)
    {
        $categoria = $articulo->category;
        if (is_null($categoria) || trim((string) $categoria->name) === '' || $categoria->name === SeoPaginas::CATEGORIA_EXCLUIDA) {
            return null;
        }

        $texto = trim((string) $categoria->name);
        $sub = $articulo->sub_category;
        if (!is_null($sub) && trim((string) $sub->name) !== '' && $sub->category_id == $categoria->id) {
            $texto .= ' > '.trim((string) $sub->name);
        }
        return $texto;
    }

    /**
     * La condicion del articulo para schema.org y Merchant: 'new', 'used' o 'refurbished'.
     * Sale del NOMBRE de la condicion cargada en el ERP (sin distinguir mayusculas ni tildes):
     * contiene "reacondicion" -> refurbished; contiene "usad" -> used; todo lo demas (incluso sin
     * condicion) -> new.
     *
     * @param  \App\Article  $articulo  Con `condition` cargada.
     * @return string  new | used | refurbished
     */
    static function condicion($articulo)
    {
        $condicion = $articulo->condition;
        if (is_null($condicion)) {
            return 'new';
        }

        $nombre = Str::ascii(mb_strtolower((string) $condicion->name, 'UTF-8'));
        if (strpos($nombre, 'reacondicion') !== false) {
            return 'refurbished';
        }
        if (strpos($nombre, 'usad') !== false) {
            return 'used';
        }
        return 'new';
    }

    /**
     * La URL de schema.org (`itemCondition`) de una condicion devuelta por condicion().
     *
     * @param  string  $condicion  new | used | refurbished
     * @return string
     */
    static function urlDeCondicion($condicion)
    {
        $urls = [
            'used'        => 'https://schema.org/UsedCondition',
            'refurbished' => 'https://schema.org/RefurbishedCondition',
        ];
        return $urls[$condicion] ?? 'https://schema.org/NewCondition';
    }

    /**
     * Propiedades extra para `additionalProperty` (Bodega y Cepa, que en un vino son lo que la
     * gente busca), como pares [nombre, valor].
     *
     * @param  \App\Article  $articulo  Con `bodega` y `cepa` cargadas.
     * @return array<int, array{0: string, 1: string}>
     */
    static function propiedades($articulo)
    {
        $propiedades = [];
        foreach (['Bodega' => $articulo->bodega, 'Cepa' => $articulo->cepa] as $nombre => $origen) {
            if (!is_null($origen) && trim((string) $origen->name) !== '') {
                $propiedades[] = [$nombre, trim((string) $origen->name)];
            }
        }
        return $propiedades;
    }

    /**
     * El texto largo de la ficha, con cortes de renglon: descripcion por canal -> filas de
     * `descriptions` -> campo `descripcion` del articulo. Es el bloque que vivia en
     * SeoPaginas::fichaDeArticulo, movido sin cambios para compartirlo con el catalogo y el feed.
     *
     * @param  \App\Article  $articulo  Con `descriptions` cargada.
     * @return string  '' si el articulo no tiene ningun texto.
     */
    static function textoLargo($articulo)
    {
        /* Lo mismo que pinta components/article/components/Description.vue: cada descripcion
           con su titulo y su contenido (que puede traer HTML del editor del ERP). */
        /* Mision descripcion-articulo-por-canal: si la ficha tiene descripcion resuelta (HTML de Tienda online, o
           Categoria manual, que puede ser ''), es la unica que dice la pagina: ni filas ni `descripcion` antigua. Con
           null (fuente rows o legado) sigue el camino de siempre. */
        $resuelta = DescripcionPorCanalHelper::resolver($articulo->getAttributes());

        if (!is_null($resuelta)) {
            $texto_largo = SeoContexto::textoConRenglones($resuelta);
        } else {
            $renglones = [];
            foreach ($articulo->descriptions as $descripcion) {
                $renglones[] = SeoContexto::textoPlano($descripcion->title);
                $renglones[] = SeoContexto::textoConRenglones($descripcion->content);
            }
            $texto_largo = trim(implode("\n", array_filter($renglones, function ($r) { return $r !== ''; })));
        }

        /* 🔴 Respaldo: el campo "Descripcion" del articulo (columna `articles.descripcion`, texto
           libre del ERP). La ficha visible de tienda-spa (helpers/descripcion_articulo.js) lo usa
           cuando el articulo no tiene NINGUNA descripcion con titulo, y esta capa tiene que decir
           lo mismo que la pagina: si no, Google y WhatsApp veian la descripcion generica de un
           articulo que en la tienda si tiene descripcion. Va SOLO si lo anterior quedo vacio (con
           descripciones con titulo, el texto suelto no se usa, igual que en la pagina).
           Se lee sin select de columnas a proposito: la base de un cliente con una version
           anterior a la columna no la tiene, el atributo falta y se lee como null, o sea que en
           ese caso el respaldo simplemente no se activa. */
        if (is_null($resuelta) && $texto_largo === '') {
            $texto_largo = SeoContexto::textoConRenglones($articulo->descripcion);
        }

        return $texto_largo;
    }

    /**
     * El titulo del articulo para el feed de Merchant: si el nombre viene TODO en mayusculas
     * (como lo cargan muchos comercios) pasa a "Tipo Titulo", porque Google desaprueba los
     * titulos en mayusculas; si no, queda como esta. En la pagina y en el JSON-LD el nombre no
     * se toca. No recorta el largo: eso lo hace el feed.
     *
     * @param  string|null  $nombre
     * @return string
     */
    static function tituloParaFeed($nombre)
    {
        $nombre = trim((string) $nombre);
        $minusculas = mb_strtolower($nombre, 'UTF-8');

        /* "Todo en mayusculas" = sin minusculas y con al menos una letra (un nombre "500" no cambia). */
        if ($nombre !== '' && $nombre === mb_strtoupper($nombre, 'UTF-8') && $nombre !== $minusculas) {
            return mb_convert_case($minusculas, MB_CASE_TITLE, 'UTF-8');
        }
        return $nombre;
    }
}
