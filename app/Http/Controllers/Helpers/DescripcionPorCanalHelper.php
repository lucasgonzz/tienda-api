<?php

namespace App\Http\Controllers\Helpers;

/**
 * La descripción pública de la ficha por canal (misión descripcion-articulo-por-canal, 10/12/2026).
 *
 * empresa-api agrega a `articles` `general_description` (Categoría), `online_store_description` (Tienda online),
 * `general_description_source` (null legado, `rows` proyección de las filas, `manual` edición del formulario), y dos
 * columnas internas que nunca salen al público (`general_description_backup`, `meli_description_html`). tienda-api
 * no tiene migraciones: una base de empresa-api anterior no trae ninguna, así que todo se resuelve sobre los
 * atributos ya cargados en el modelo, sin consultar el esquema ni la base.
 *
 * Precedencia de `description_html`:
 *   1. Tienda online con contenido (texto o una imagen sola).
 *   2. Fuente `manual`: Categoría, o '' si quedó en blanco (así la tienda nueva no resucita las filas viejas).
 *   3. Si no: null. La tienda pinta las filas de `descriptions`, que siguen viajando como hoy.
 */
class DescripcionPorCanalHelper
{
    /** Columnas que no salen en la serialización pública: crudas (ya resueltas en la clave derivada) y privadas. */
    const COLUMNAS_OCULTAS = [
        'general_description',
        'general_description_source',
        'online_store_description',
        'general_description_backup',
        'meli_description_html',
    ];

    /**
     * Una imagen con origen seguro cuenta como contenido (mismo criterio que empresa-api): data:image png, gif o
     * jpeg; http o https con host; o una ruta del sitio (`/x`, no `//host` ni `/\`).
     */
    const IMAGEN_SEGURA = '/<img\b[^>]*\bsrc\s*=\s*(["\'])\s*(?:data:image\/(?:png|gif|jpeg)[;,]|https?:\/\/[^\s"\'\/]|\/(?![\/\\\\\s"\']))/i';

    /**
     * @param  array  $atributos  Atributos crudos del artículo (pueden faltar todas las columnas nuevas).
     * @return string|null  null si no hay valor que gobierne (el consumidor usa las filas).
     */
    public static function resolver(array $atributos)
    {
        $propia = $atributos['online_store_description'] ?? null;

        if (self::tiene_contenido($propia)) {
            return $propia;
        }

        if (($atributos['general_description_source'] ?? null) === 'manual') {
            $categoria = $atributos['general_description'] ?? null;

            return self::tiene_contenido($categoria) ? $categoria : '';
        }

        return null;
    }

    /**
     * ¿El HTML dice algo? Texto visible, o una imagen segura aunque no haya texto. Un `<p><br></p>` o `&nbsp;`
     * del editor es vacío.
     *
     * @param  mixed  $html
     * @return bool
     */
    public static function tiene_contenido($html)
    {
        if (!is_string($html) || $html === '') {
            return false;
        }

        if (preg_match(self::IMAGEN_SEGURA, $html)) {
            return true;
        }

        $texto = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $sin_blancos = preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $texto);

        /* Con UTF-8 inválido preg_replace devuelve null: no es contenido (null !== '' lo daba por cierto). */
        return is_string($sin_blancos) && $sin_blancos !== '';
    }
}
