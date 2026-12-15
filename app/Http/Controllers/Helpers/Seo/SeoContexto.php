<?php

namespace App\Http\Controllers\Helpers\Seo;

use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\CommerceHelper;
use App\Services\Envios\CotizadorDeEnviosService;
use App\User;
use Illuminate\Support\Facades\Cache;

/**
 * Todo lo que una respuesta SEO necesita saber del comercio, resuelto UNA vez por request
 * (mision seo-tiendas, 23/9/2026).
 *
 * Los dos endpoints de /api/seo los consume `seo.php`, la capa PHP que vive en el dist de
 * tienda-spa y que le arma el HTML crudo a los crawlers (Google, WhatsApp, Facebook, las IA).
 * Lo que sale de aca termina en el <head> y en el <body> estatico de la tienda, o sea que
 * cualquier regla que la SPA respete —que precio se ve, como se arma una URL, que imagen se
 * muestra— tiene que valer IGUAL aca. Si no, Google indexa una tienda que no es la que ve el
 * usuario (o peor: publica un precio que la tienda esconde).
 *
 * Por eso esta clase concentra:
 *   - el `sitio` (el origen con el que se arman las URLs absolutas);
 *   - la visibilidad de precio para un visitante ANONIMO (un crawler nunca tiene sesion);
 *   - la resolucion de imagenes a URL absoluta;
 *   - el `slugRuta` que usa la SPA para las rutas de categorias/marcas;
 *   - la limpieza de texto para las descripciones.
 */
class SeoContexto
{
    /**
     * Prefijo de Cloudinary que usa la SPA para las imagenes de un comercio con
     * `from_cloudinary` (components/catalogo/Category.vue::resolve_tile_image_url).
     */
    const CLOUDINARY = 'https://res.cloudinary.com/lucas-cn/image/upload/q_auto,f_auto/';

    /**
     * El `sitio` que se acepta del request. Es la regex del contrato A del plan: esquema, host
     * en minusculas y puerto opcional — nada de path, query, comillas ni `javascript:`.
     * Todo lo que no pase cae al `online` del comercio, y si tampoco, a URLs relativas.
     */
    const REGEX_SITIO = '/^https?:\/\/[a-z0-9.-]+(:\d+)?$/';

    /** @var \App\User */
    public $commerce;

    /** @var \App\OnlineConfiguration */
    public $config;

    /** @var string  Origen sin barra final, o '' si no hay ninguno valido. */
    public $sitio;

    /** @var string  Nombre publico del comercio (company_name, o name si no tiene). */
    public $nombre;

    /** Segundos que se cachea lo que cuesta calcular de las entregas (envio por correo). */
    const CACHE_DE_ENTREGAS = 600;

    /** @var bool|null  Memo de precio_publico(). */
    private $precio_publico = null;

    /**
     * Arma el contexto, o devuelve null si el comercio no existe o no tiene tienda configurada.
     *
     * 🔴 Ese null se traduce en un 404 HTTP (no en `estado: 404` adentro de un 200). La
     * diferencia importa: con un commerce_id mal compilado en el build, un `estado: 404`
     * haria que seo.php le conteste 404 a Google en TODAS las paginas de la tienda. Un 404
     * HTTP, en cambio, es "la API no pudo contestar" y seo.php cae al index.html de siempre.
     *
     * @param  int|string  $commerce_id
     * @param  string|null  $sitio_pedido  El `sitio` del query string, sin validar.
     * @return self|null
     */
    static function armar($commerce_id, $sitio_pedido)
    {
        $commerce = User::where('id', $commerce_id)
            ->select('id', 'name', 'company_name', 'email', 'phone', 'image_url', 'hosting_image_url', 'from_cloudinary', 'online')
            ->with('addresses', 'online_configuration.online_price_type')
            ->first();

        if (is_null($commerce) || is_null($commerce->online_configuration)) {
            return null;
        }

        $contexto = new self;
        $contexto->commerce = $commerce;
        $contexto->config   = $commerce->online_configuration;
        $contexto->nombre   = self::primeroNoVacio([$commerce->company_name, $commerce->name], 'Tienda online');
        $contexto->sitio    = self::resolverSitio($sitio_pedido, $commerce->online);

        return $contexto;
    }

    /**
     * El origen para las URLs absolutas: el `sitio` del request si pasa la regex; si no, el
     * `online` del comercio (que en la base suele estar SIN esquema, ej. `tienda.local:8001`,
     * y por eso se le antepone https://); si tampoco, '' y todo sale relativo.
     *
     * @param  string|null  $sitio_pedido
     * @param  string|null  $online
     * @return string
     */
    static function resolverSitio($sitio_pedido, $online)
    {
        if (is_string($sitio_pedido)) {
            $sitio = rtrim(strtolower(trim($sitio_pedido)), '/');
            if (preg_match(self::REGEX_SITIO, $sitio)) {
                return $sitio;
            }
        }

        if (is_string($online) && trim($online) !== '') {
            $sitio = rtrim(strtolower(trim($online)), '/');
            if (!preg_match('/^https?:\/\//', $sitio)) {
                $sitio = 'https://'.$sitio;
            }
            if (preg_match(self::REGEX_SITIO, $sitio)) {
                return $sitio;
            }
        }

        return '';
    }

    /**
     * URL (absoluta si hay sitio) de un path que ya viene armado con segmentos codificados.
     *
     * @param  string  $path  Empieza con '/'.
     * @return string
     */
    function url($path)
    {
        return $this->sitio.$path;
    }

    /**
     * Arma un path a partir de segmentos crudos, codificando cada uno con codificarSegmento().
     *
     * @param  array  $segmentos
     * @return string
     */
    static function path(array $segmentos)
    {
        $codificados = [];
        foreach ($segmentos as $segmento) {
            $codificados[] = self::codificarSegmento((string) $segmento);
        }
        return '/'.implode('/', $codificados);
    }

    /**
     * Codifica un segmento de path SOLO en lo que rompe la URL, y deja las letras no ASCII
     * (tildes, eñe) tal cual.
     *
     * Por que no rawurlencode() a secas: la SPA arma sus rutas con routeString() —minusculas
     * y espacios a guiones, nada mas— y vue-router las deja con la eñe cruda. La canonica
     * tiene que dar igual en los dos lados, asi que aca tampoco se tocan las letras. Lo que si
     * se codifica es lo que partiria la URL en otro lado: '/', '?', '#', '%', comillas, '<'...
     * (una categoria "Vinos/Espumantes" no puede convertirse en dos segmentos).
     *
     * El sitemap, que por protocolo necesita URLs RFC 3986, pasa esto despues por
     * SeoSitemap::uriAscii().
     *
     * @param  string  $segmento
     * @return string
     */
    static function codificarSegmento($segmento)
    {
        return preg_replace_callback('/[^A-Za-z0-9\-._~!$&\'()*+,;=:@\x80-\xFF]/', function ($match) {
            return rawurlencode($match[0]);
        }, $segmento);
    }

    /**
     * El slug de ruta de la SPA: `value.toLowerCase().replaceAll(' ', '-')` (routeString, en
     * src/mixins/generals.js). NO quita tildes ni otros caracteres, a proposito: la SPA
     * tampoco, y si este lado normalizara distinto, la canonica de la API no coincidiria con
     * la de la SPA.
     *
     * @param  string|null  $nombre
     * @return string
     */
    static function slugRuta($nombre)
    {
        return str_replace(' ', '-', mb_strtolower((string) $nombre, 'UTF-8'));
    }

    /**
     * ¿Un visitante sin sesion ve precios en esta tienda? Es la pregunta que se hace un
     * crawler, y la respuesta tiene que ser la MISMA que la de la tienda: publicar en el
     * JSON-LD un precio que la tienda esconde es filtrarlo, y a Google encima.
     *
     * Se cumple solo si se cumplen las tres:
     *   1. ArticleHelper::anonimo_puede_ver_precios() — el espejo servidor de
     *      puede_ver_precios() de la SPA (register_to_buy + slug de online_price_type). Es la
     *      misma regla que ya aplica checkPriceTypes() y que clava
     *      tests/Feature/VisibilidadDePrecios.
     *   2. `online_price_type` cargado: la ficha de la SPA (components/article/components/
     *      data/Price.vue:3) no dibuja precio sin el, aunque el punto 1 de verdadero.
     *   3. SIN la extension `lista_de_precios_por_rango_de_cantidad_vendida`. Con ella el
     *      precio que muestra la SPA sale de los rangos por categoria (articlePriceEfectivo)
     *      y no de final_price. Replicar ese calculo aca para un dato opcional del JSON-LD es
     *      un riesgo sin premio: ante la duda, sin precio.
     *
     * @return bool
     */
    function precioPublico()
    {
        if (is_null($this->precio_publico)) {
            $this->precio_publico = ArticleHelper::anonimo_puede_ver_precios($this->commerce->id)
                && !is_null($this->config->online_price_type)
                && !CommerceHelper::hasExtencion('lista_de_precios_por_rango_de_cantidad_vendida', null, $this->commerce->id);
        }
        return $this->precio_publico;
    }

    /**
     * El precio que la tienda le muestra al anonimo para un articulo o promocion, o null.
     *
     * Para un Article, `final_price` tiene que venir YA resuelto por
     * ArticleHelper::checkPriceTypes() (lista de position mas alta visible al publico). Aca se
     * suman las reglas de la SPA que viven en articlePriceEfectivo() (mixins/generals.js):
     * `precio_pausado` → no hay importe (la SPA muestra un texto), y el recargo
     * `online_price_surchage` con Math.round.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $modelo
     * @return float|null
     */
    function precio($modelo)
    {
        if (!$this->precioPublico()) {
            return null;
        }
        if ((int) $modelo->precio_pausado === 1) {
            return null;
        }
        if (is_null($modelo->final_price) || !is_numeric($modelo->final_price)) {
            return null;
        }

        $precio = (float) $modelo->final_price;
        if ($precio <= 0) {
            return null;
        }

        $recargo = $this->config->online_price_surchage;
        if (!empty($recargo) && is_numeric($recargo)) {
            $precio += $precio * (float) $recargo / 100;
            $precio = round($precio);
        }

        return round($precio, 2);
    }

    /**
     * Precio en formato argentino para el texto: "$ 12.345" o "$ 12.345,50".
     *
     * @param  float  $precio
     * @return string
     */
    static function formatearPrecio($precio)
    {
        $decimales = (round($precio) == $precio) ? 0 : 2;
        return '$ '.number_format($precio, $decimales, ',', '.');
    }

    /**
     * ¿El articulo esta disponible? Mismo criterio que scopeCheckStock de Article, pero
     * mirando UN articulo (la ficha no filtra por stock: se ve igual, y el JSON-LD dice
     * OutOfStock).
     *
     * @param  \Illuminate\Database\Eloquent\Model  $modelo
     * @return bool
     */
    function hayStock($modelo)
    {
        if ($this->config->ignorar_stock) {
            return true;
        }
        /* Con la reserva activa el catalogo ya trae el disponible calculado por tanda
           (SeoCatalogo::precalcularStock): evita la consulta por articulo del accesor `stock`. */
        $stock = array_key_exists(SeoCatalogo::ATRIBUTO_STOCK, $modelo->getAttributes())
            ? $modelo->getAttribute(SeoCatalogo::ATRIBUTO_STOCK)
            : $modelo->stock;
        if (is_null($stock)) {
            return !$this->config->stock_null_equal_0;
        }
        return (float) $stock > 0;
    }

    /**
     * La URL que va en el campo `imagen` del contrato -el que termina en og:image/twitter:image
     * del <head>-: si `$urlAbsoluta` es una imagen de un origen que el conversor acepta
     * (SeoImagenCompartir::origenPermitido()), la cambia por la URL limpia del conversor propio
     * (GET /api/seo/imagen-compartir/<token>.jpg, mision og-imagen-android); si no, o si es null,
     * la devuelve tal cual. Reglas, en orden: null/vacio o origen no permitido -> tal cual; `.svg`
     * -> tal cual (GD no lo decodifica); logo `.png/.jpg/.jpeg` -> tal cual; todo lo demas -> URL
     * del conversor (cualquier formato de la foto de un articulo, y logos webp o de Cloudinary
     * sin extension).
     *
     * Por que: WhatsApp -sobre todo en Android- no siempre decodifica webp ni una imagen de forma
     * y peso impredecibles para armar la miniatura del preview al compartir un link, aunque el
     * archivo sea valido y cualquier navegador lo abra sin drama. La foto de un articulo SIEMPRE
     * se guarda en .webp (ImageController de empresa-api) y no hay ninguna version alternativa
     * guardada en ningun lado, asi que no hay backfill posible: hay que convertir al vuelo.
     * Antes solo se reescribia `.webp` y SIN mirar el host: uno ajeno salia apuntando a un
     * conversor que lo rechaza con 400 (og:image roto).
     *
     * 🔴 SOLO para este campo singular. `imagenes()` e `imagenPrincipal()` NO pasan por aca: las
     * usa el array `image` del JSON-LD (Google decodifica webp sin drama) y el `<img>` del
     * cuerpo pre-render (lo tapa un overlay hasta que Vue monta). Convertir esos tambien seria
     * trabajo -y riesgo de una transformacion mal aplicada- sin ningun premio.
     *
     * @param  string|null  $urlAbsoluta
     * @param  bool  $es_logo  true si la imagen es el logo del comercio (los png/jpg quedan directos).
     * @return string|null
     */
    static function paraCompartir($urlAbsoluta, $es_logo = false)
    {
        if (!is_string($urlAbsoluta) || trim($urlAbsoluta) === '') {
            return $urlAbsoluta;
        }

        /* Fuera del allowlist del conversor (host ajeno, http) el conversor respondería 400 y el
           og:image saldria roto: se deja la URL tal cual. */
        if (!SeoImagenCompartir::origenPermitido($urlAbsoluta)) {
            return $urlAbsoluta;
        }

        $path = parse_url($urlAbsoluta, PHP_URL_PATH);
        $extension = is_string($path) ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : '';

        /* GD no decodifica svg. */
        if ($extension === 'svg') {
            return $urlAbsoluta;
        }

        /* Un logo png/jpg se deja como esta: un logo blanco sobre transparente, aplanado sobre
           blanco, desapareceria. Los logos webp o de Cloudinary sin extension si se convierten. */
        if ($es_logo && in_array($extension, ['png', 'jpg', 'jpeg'], true)) {
            return $urlAbsoluta;
        }

        return SeoImagenCompartir::urlParaCompartir($urlAbsoluta);
    }

    /**
     * Pasa una URL de imagen guardada en la base a URL absoluta, o null si no se puede.
     *
     * Replica components/catalogo/Category.vue::resolve_tile_image_url(): lo que ya es http(s)
     * va tal cual; con `from_cloudinary` lo demas es un public id de Cloudinary. Un path
     * relativo sin Cloudinary no tiene un host conocido desde aca: null (el llamador cae a la
     * imagen por defecto o al logo), porque una URL relativa en og:image no le sirve a nadie.
     *
     * @param  string|null  $cruda
     * @return string|null
     */
    function absolutizarImagen($cruda)
    {
        if (!is_string($cruda) || trim($cruda) === '') {
            return null;
        }
        $cruda = trim($cruda);
        if (preg_match('/^https?:\/\//i', $cruda)) {
            return $cruda;
        }
        if (strpos($cruda, '//') === 0) {
            return 'https:'.$cruda;
        }
        if ($this->commerce->from_cloudinary) {
            return self::CLOUDINARY.ltrim($cruda, '/');
        }
        return null;
    }

    /**
     * Todas las imagenes de un articulo/promocion, absolutas, en el orden en que la SPA las
     * muestra (images[0] es la principal: mixins/generals.js::articleImage()).
     *
     * @param  \Illuminate\Database\Eloquent\Model  $modelo  Con `images` cargada.
     * @return array<int, string>
     */
    function imagenes($modelo)
    {
        $urls = [];
        foreach ($modelo->images as $imagen) {
            $url = $this->absolutizarImagen($imagen->hosting_url);
            if (!is_null($url)) {
                $urls[] = $url;
            }
        }
        return $urls;
    }

    /**
     * La imagen principal de un articulo: la primera propia, o la imagen por defecto de la
     * tienda (online_configuration.default_article_image_url), igual que articleImage().
     *
     * @param  \Illuminate\Database\Eloquent\Model  $modelo
     * @return string|null
     */
    function imagenPrincipal($modelo)
    {
        $imagenes = $this->imagenes($modelo);
        if (count($imagenes)) {
            return $imagenes[0];
        }
        return $this->absolutizarImagen($this->config->default_article_image_url);
    }

    /**
     * El logo de la tienda: online_configuration.logo_url, o el image_url del comercio
     * (components/nav/BrandBtn.vue).
     *
     * @return string|null
     */
    function logo()
    {
        $logo = $this->absolutizarImagen($this->config->logo_url);
        if (is_null($logo)) {
            $logo = $this->absolutizarImagen($this->commerce->image_url);
        }
        if (is_null($logo)) {
            $logo = $this->absolutizarImagen($this->commerce->hosting_image_url);
        }
        return $logo;
    }

    /**
     * La localidad del comercio para los textos: la ciudad de la sucursal principal (la misma
     * que elige SeoPaginas::direccion(): la marcada `default_address` o la primera), y si la
     * provincia existe y es distinta de la ciudad, "Ciudad, Provincia". Sin ciudad devuelve ''
     * (la provincia sola no ubica a nadie, mismo criterio que la direccion del Store).
     *
     * 🔴 La misma regla esta escrita en tienda-spa (src/helpers/localidad_comercio.js) para las
     * descripciones que arma la SPA: si se cambia aca, se cambia alla.
     *
     * @return string
     */
    function localidad()
    {
        $direccion = SeoPaginas::direccion($this);
        if (is_null($direccion) || $direccion['ciudad'] === '') {
            return '';
        }

        $localidad = $direccion['ciudad'];
        if ($direccion['provincia'] !== '' && mb_strtolower($direccion['provincia'], 'UTF-8') !== mb_strtolower($localidad, 'UTF-8')) {
            $localidad .= ', '.$direccion['provincia'];
        }
        return $localidad;
    }

    /**
     * Los perfiles del comercio en redes que se pueden publicar como `sameAs` y en el footer:
     * solo los que son una URL http(s) valida (la base trae cargas como 'htts://instagram.com').
     *
     * @return array<string, string>  Clave 'instagram' / 'facebook' => URL, en ese orden. Solo las validas.
     */
    function redes()
    {
        $redes = [];
        foreach (['instagram', 'facebook'] as $red) {
            $url = trim((string) $this->config->{$red});
            if ($url !== '' && preg_match('/^https?:\/\//i', $url) && filter_var($url, FILTER_VALIDATE_URL)) {
                $redes[$red] = $url;
            }
        }
        return $redes;
    }

    /**
     * ¿Un flag de la configuracion online esta activo? Mismo criterio que `flag_activo` de la SPA:
     * 1, '1' o true (la base devuelve enteros o cadenas segun el driver).
     *
     * @param  mixed  $valor
     * @return bool
     */
    static function flagActivo($valor)
    {
        return $valor === 1 || $valor === '1' || $valor === true;
    }

    /**
     * Los renglones de "Envio y retiro" que la tienda ofrece, en el mismo orden y con las mismas
     * condiciones que components/article/components/data/Envio.vue. Nada configurado -> [].
     *
     *   - `has_delivery` activo             -> "Envíos a domicilio."
     *   - envio por correo (Zipnova/Andreani) -> "Envíos por correo." (+ " Envío gratis desde $ X." si hay umbral)
     *   - `retiro_por_local` activo         -> "Retiro gratis por el local[: <direccion>]." (o "por nuestro depósito")
     *
     * Lo unico que cuesta consultas es la disponibilidad del correo (tablas de Zipnova/Andreani):
     * eso se cachea 10 minutos por comercio. Los flags y la direccion salen de lo que el contexto
     * ya tiene cargado, asi que un cambio de configuracion se ve al instante y la ficha no suma
     * consultas (guarda CA16b).
     *
     * @return array<int, string>
     */
    function entregas()
    {
        $renglones = [];

        if (self::flagActivo($this->config->has_delivery)) {
            $renglones[] = 'Envíos a domicilio.';
        }

        $correo = $this->correo();
        if ($correo['envios_correo']) {
            $texto = 'Envíos por correo.';
            if (is_numeric($correo['envio_gratis_desde']) && (float) $correo['envio_gratis_desde'] > 0) {
                $texto .= ' Envío gratis desde '.self::formatearPrecio((float) $correo['envio_gratis_desde']).'.';
            }
            $renglones[] = $texto;
        }

        if (self::flagActivo($this->config->retiro_por_local)) {
            $texto = self::flagActivo($this->config->leyenda_retiro_deposito)
                ? 'Retiro gratis por nuestro depósito'
                : 'Retiro gratis por el local';
            $direccion = SeoPaginas::direccionEnTexto($this);
            if ($direccion !== '') {
                $texto .= ': '.$direccion;
            }
            $renglones[] = $texto.'.';
        }

        return $renglones;
    }

    /**
     * Si el comercio ofrece envio por correo y desde que monto es gratis, cacheado
     * CACHE_DE_ENTREGAS segundos. Si el servicio de envios falla o cambia de forma se degrada a
     * "sin correo": la capa SEO nunca puede romper una pagina por esto.
     *
     * @return array{envios_correo: bool, envio_gratis_desde: float|int|string|null}
     */
    private function correo()
    {
        return Cache::remember('seo:entregas:'.$this->commerce->id, self::CACHE_DE_ENTREGAS, function () {
            try {
                $disponibilidad = CotizadorDeEnviosService::disponibilidad_publica($this->commerce->id);
            } catch (\Throwable $e) {
                $disponibilidad = [];
            }
            return [
                'envios_correo'      => !empty($disponibilidad['envios_correo']),
                'envio_gratis_desde' => $disponibilidad['envios_correo_config']['envio_gratis_desde'] ?? null,
            ];
        });
    }

    /**
     * Texto plano a partir de algo que puede traer HTML (las descripciones del ERP se cargan
     * con editor y la SPA las pinta con v-html): sin etiquetas, sin entidades, con los
     * espacios colapsados.
     *
     * @param  string|null  $html
     * @return string
     */
    static function textoPlano($html)
    {
        return trim(str_replace("\n", ' ', self::textoConRenglones($html)));
    }

    /**
     * Texto plano conservando los cortes de renglon (para los parrafos del cuerpo).
     *
     * Las etiquetas de bloque (p, div, li, br, h1..h6...) cortan renglon; las de linea (b, i,
     * span, a...) se sacan SIN dejar espacio, para que "<b>ciruela</b>." quede "ciruela." y
     * no "ciruela .". El &nbsp; se vuelve un espacio comun: \s de PCRE no lo reconoce.
     *
     * @param  string|null  $html
     * @return string
     */
    static function textoConRenglones($html)
    {
        $bloques = '/<\s*br\s*\/?>|<\/?\s*(p|div|li|ul|ol|h[1-6]|tr|td|th|table|section|article|blockquote|header|footer)\b[^>]*>/iu';
        $texto = preg_replace($bloques, "\n", (string) $html);
        $texto = preg_replace('/<[^>]*>/u', '', (string) $texto);
        $texto = html_entity_decode((string) $texto, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = str_replace(["\u{00A0}", "\r"], [' ', "\n"], $texto);

        $renglones = [];
        foreach (explode("\n", $texto) as $renglon) {
            $renglon = trim((string) preg_replace('/[ \t\f\v]+/u', ' ', $renglon));
            if ($renglon !== '') {
                $renglones[] = $renglon;
            }
        }
        return implode("\n", $renglones);
    }

    /**
     * Corta un texto plano para la meta description: si pasa de 160 caracteres, lo corta en
     * 155 en el ultimo espacio y le pone '…'. Nunca devuelve mas de 160.
     *
     * @param  string  $texto
     * @return string
     */
    static function cortar($texto, $maximo = 160, $corte = 155)
    {
        $texto = trim($texto);
        if (mb_strlen($texto, 'UTF-8') <= $maximo) {
            return $texto;
        }
        $cortado = mb_substr($texto, 0, $corte, 'UTF-8');
        $espacio = mb_strrpos($cortado, ' ', 0, 'UTF-8');
        if ($espacio !== false && $espacio > 60) {
            $cortado = mb_substr($cortado, 0, $espacio, 'UTF-8');
        }
        // 🔴 Con regex /u y no con rtrim(): rtrim() trabaja por BYTES y la raya y el guion largo
        // meten en la lista bytes que son parte de cualquier caracter multibyte ("ELABORÓ" quedaba
        // con un byte suelto, json_encode fallaba y la pagina entera perdia la capa SEO con un 500).
        return preg_replace('/[\s,.;:\-–—]+$/u', '', $cortado).'…';
    }

    /**
     * El primer valor no vacio de la lista (tras trim), o el default.
     *
     * @param  array  $valores
     * @param  string  $default
     * @return string
     */
    static function primeroNoVacio(array $valores, $default = '')
    {
        foreach ($valores as $valor) {
            if (is_string($valor) && trim($valor) !== '') {
                return trim($valor);
            }
        }
        return $default;
    }
}
