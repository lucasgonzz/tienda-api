<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\Seo\SeoContexto;
use App\Http\Controllers\Helpers\Seo\SeoFeedGoogle;
use App\Http\Controllers\Helpers\Seo\SeoImagenCompartir;
use App\Http\Controllers\Helpers\Seo\SeoLlms;
use App\Http\Controllers\Helpers\Seo\SeoPaginas;
use App\Http\Controllers\Helpers\Seo\SeoSitemap;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Los dos endpoints que consume seo.php, la capa PHP server-side de tienda-spa (mision
 * seo-tiendas, 23/9/2026; plan en _cruzado/misiones/20260923-seo-tiendas/plan.md).
 *
 * El problema que resuelven: una tienda es una SPA, y lo que ve un crawler sin JavaScript
 * —WhatsApp, Facebook, Bing en primera pasada, las IA, y Google antes de renderizar— es un
 * <div id=app> vacio con un <noscript> en ingles. Google llego a indexar truvaribebidas.com.ar
 * con la descripcion "We're sorry but Truvari doesn't work properly without JavaScript".
 *
 * seo.php le pide a esta API el head (titulo, descripcion, canonica, og, JSON-LD) y un cuerpo
 * estatico con links reales para cada ruta, y los inyecta en el index.html. Vue monta encima y
 * reemplaza el cuerpo: el usuario ve la tienda de siempre.
 *
 * 🔴 Contrato de compatibilidad (el plan, "Compatibilidad del contrato A"): cualquier
 * respuesta HTTP que no sea 200 es "la API no pudo contestar" y seo.php sirve el index.html
 * de hoy. Por eso `pagina` contesta 200 hasta para una ruta inexistente (el 404 va en
 * `estado`), y reserva el 404 HTTP para "este comercio no tiene tienda", que no es una pagina
 * que no existe sino una API que no puede contestar por el.
 */
class SeoController extends Controller
{
    /** Segundos de cache del sitemap. seo.php lo cachea ademas 6 h de su lado. */
    const CACHE_DEL_SITEMAP = 3600;

    /** Segundos de cache de llms.txt, llms-full.txt y el feed de Google (seo.php los cachea 1 h mas de su lado). */
    const CACHE_DE_TEXTOS = 3600;

    /**
     * GET /api/seo/pagina/{commerce_id}?ruta=<path>&sitio=<origen>
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int|string  $commerce_id
     * @return \Illuminate\Http\JsonResponse
     */
    function pagina(Request $request, $commerce_id)
    {
        $ctx = $this->contexto($request, $commerce_id);
        if (is_null($ctx)) {
            return response()->json(['message' => 'El comercio no tiene tienda online.'], 404);
        }

        $pagina = (new SeoPaginas($ctx))->responder($request->query('ruta', '/'));

        /* Deja la imagen de la vista previa convertida para DESPUES de responder: asi el telefono
           que arma el preview no paga la primera conversion (1-2 s). No suma latencia a esta
           respuesta (ver SeoImagenCompartir::programarPrecalentado()). */
        SeoImagenCompartir::programarPrecalentado($pagina['imagen'] ?? null);

        return response()->json($pagina, 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * GET /api/seo/sitemap/{commerce_id}?sitio=<origen>
     *
     * Cacheado una hora por comercio + sitio (el sitio entra en la clave porque las URLs son
     * absolutas: la misma tienda pedida con otro host es otro XML). El driver es el del .env
     * (`file` por defecto en config/cache.php; `array` en los tests, que no persiste entre
     * requests de procesos distintos y no ensucia nada).
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int|string  $commerce_id
     * @return \Illuminate\Http\Response
     */
    function sitemap(Request $request, $commerce_id)
    {
        $ctx = $this->contexto($request, $commerce_id);
        if (is_null($ctx)) {
            return response()->json(['message' => 'El comercio no tiene tienda online.'], 404);
        }

        $clave = 'seo:sitemap:'.$ctx->commerce->id.':'.md5($ctx->sitio);
        $xml = Cache::remember($clave, self::CACHE_DEL_SITEMAP, function () use ($ctx) {
            return (new SeoSitemap($ctx))->generar();
        });

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    /**
     * GET /api/seo/llms/{commerce_id}?sitio=<origen>
     *
     * La guia en markdown para asistentes de IA (mision tienda-seo-ia). Cacheada una hora por
     * comercio + sitio, como el sitemap.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int|string  $commerce_id
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    function llms(Request $request, $commerce_id)
    {
        return $this->textoCacheado($request, $commerce_id, 'llms', 'text/plain; charset=UTF-8', function ($ctx) {
            return (new SeoLlms($ctx))->indice();
        });
    }

    /**
     * GET /api/seo/llms-full/{commerce_id}?sitio=<origen>
     *
     * El catalogo completo en markdown (hasta SeoLlms::TOPE_DE_PRODUCTOS productos), cacheado una
     * hora por comercio + sitio. Es el endpoint mas pesado de la capa SEO: por eso la cache y el
     * throttle propio de la ruta.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int|string  $commerce_id
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    function llmsFull(Request $request, $commerce_id)
    {
        return $this->textoCacheado($request, $commerce_id, 'llms-full', 'text/plain; charset=UTF-8', function ($ctx) {
            return (new SeoLlms($ctx))->catalogoCompleto();
        });
    }

    /**
     * GET /api/seo/feed-google/{commerce_id}?sitio=<origen>
     *
     * El feed RSS 2.0 para Google Merchant Center, cacheado una hora por comercio + sitio (el
     * precio puede quedar hasta 2 h viejo contando la cache de seo.php; Merchant ademas coteja
     * contra la ficha).
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int|string  $commerce_id
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    function feedGoogle(Request $request, $commerce_id)
    {
        return $this->textoCacheado($request, $commerce_id, 'feed-google', 'application/xml; charset=UTF-8', function ($ctx) {
            return (new SeoFeedGoogle($ctx))->generar();
        });
    }

    /**
     * Lo comun a los tres textos para maquinas: arma el contexto (404 JSON si el comercio no tiene
     * tienda), genera el texto una vez por hora y comercio + sitio, y lo devuelve con su Content-Type.
     *
     * 🔴 Privacidad: la cache es publica (la clave no lleva identidad) y ArticleHelper::checkPriceTypes()
     * lee el comprador de la sesion (`Auth('buyer')`): con un comprador logueado el texto saldria con SUS
     * precios (lista del cliente, ofertas personales) y quedaria en la cache para el siguiente anonimo.
     * Por eso, si hay un comprador autenticado, el texto se genera en el momento y NO se lee ni se
     * escribe la cache (se eligio esto en vez de forzar el contexto anonimo: no toca los helpers de
     * precios que comparten todos los endpoints). La cache solo contiene texto anonimo.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int|string  $commerce_id
     * @param  string  $tipo  Parte de la clave de cache: llms | llms-full | feed-google.
     * @param  string  $content_type
     * @param  callable  $generar  Recibe el SeoContexto y devuelve el texto.
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    private function textoCacheado(Request $request, $commerce_id, $tipo, $content_type, callable $generar)
    {
        $ctx = $this->contexto($request, $commerce_id);
        if (is_null($ctx)) {
            return response()->json(['message' => 'El comercio no tiene tienda online.'], 404);
        }

        /* Comprador logueado: respuesta propia, sin tocar la cache publica (ver la nota de privacidad). */
        if (Auth::guard('buyer')->check()) {
            return response($generar($ctx), 200, ['Content-Type' => $content_type]);
        }

        $clave = 'seo:'.$tipo.':'.$ctx->commerce->id.':'.md5($ctx->sitio);
        $texto = Cache::remember($clave, self::CACHE_DE_TEXTOS, function () use ($ctx, $generar) {
            return $generar($ctx);
        });

        return response($texto, 200, ['Content-Type' => $content_type]);
    }

    /**
     * GET /api/seo/imagen-compartir?src=<url-absoluta>
     *
     * El conversor que arma SeoContexto::paraCompartir() cuando el og:image/twitter:image de
     * una pagina es un .webp (mision og-image-webp-whatsapp). Valida el host de `src` ANTES de
     * pedir nada (SeoImagenCompartir::origenPermitido(), nunca un regex sobre la URL completa) y
     * devuelve el JPEG convertido o, ante cualquier falla, un redirect al original: el detalle
     * completo esta en SeoImagenCompartir.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
     */
    function imagenCompartir(Request $request)
    {
        $src = $request->query('src');

        if (!SeoImagenCompartir::origenPermitido($src)) {
            return response()->json(['message' => 'src invalido o con un host no permitido.'], 400);
        }

        return SeoImagenCompartir::responder($src);
    }

    /**
     * GET /api/seo/imagen-compartir/{token}.jpg
     *
     * La ruta nueva del conversor (mision og-imagen-android): el token es el `src` en base64url y
     * la URL termina en `.jpg`. Decodifica el token y valida el `src` resultante con el MISMO
     * allowlist que la ruta vieja (SeoImagenCompartir::origenPermitido()); la logica vive en
     * SeoImagenCompartir::responder().
     *
     * @param  string  $token
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
     */
    function imagenCompartirJpg($token)
    {
        $src = SeoImagenCompartir::srcDeToken($token);

        if (!SeoImagenCompartir::origenPermitido($src)) {
            return response()->json(['message' => 'src invalido o con un host no permitido.'], 400);
        }

        return SeoImagenCompartir::responder($src);
    }

    /**
     * El contexto del comercio, o null si no existe o no tiene tienda.
     *
     * El merge de `commerce_id` no es decorativo: los scopes checkOnline()/checkStock() de
     * Article leen la configuracion del comercio de request()->commerce_id (mismo truco que
     * HomeController@brands).
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int|string  $commerce_id
     * @return SeoContexto|null
     */
    private function contexto(Request $request, $commerce_id)
    {
        $request->merge(['commerce_id' => $commerce_id]);
        $sitio = $request->query('sitio');

        return SeoContexto::armar($commerce_id, is_string($sitio) ? $sitio : null);
    }
}
