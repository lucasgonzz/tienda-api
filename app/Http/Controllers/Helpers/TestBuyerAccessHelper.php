<?php

namespace App\Http\Controllers\Helpers;

use App\Article;
use App\Buyer;
use App\Category;
use App\OnlineConfiguration;
use App\OnlinePriceType;
use App\TestBuyerAuditEvent;
use App\TestBuyerGrant;
use App\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Toda la lógica del «comprador de prueba» (misión tiendas-comprador-prueba, 26/11/2026).
 *
 * Un comprador de prueba es un comprador sintético, uno por comercio, que entra por el login normal con
 * una contraseña aleatoria. La tienda lo reconoce en CADA request y sólo lo deja operar si tiene una
 * autorización vigente (`test_buyer_grants`), en la tienda de su comercio y para leer (más el carrito).
 *
 * Quién usa este helper (ninguno duplica la lógica):
 *   - `App\Http\Middleware\TestBuyerGuard`: corte por request (sesión cortada, otro comercio, sólo lectura);
 *   - `AuthController@login`: denegación y auditoría del login;
 *   - los comandos `comprador-prueba:crear|revocar|listar|fixtures-locales`.
 *
 * Seguridad (reglas que este helper hace cumplir):
 *   - falla CERRADA: sin autorización vigente se deniega; la lista de rutas permitidas es blanca;
 *   - la contraseña generada sólo se escribe en el archivo 0600 que el operador indica: nunca en la
 *     salida, en logs ni en la auditoría (los eventos guardan un motivo corto o «MÉTODO ruta», sin query
 *     ni cuerpo, y nunca reciben contraseñas, hashes, tokens ni cookies);
 *   - si el esquema (tablas de empresa-api) no existe, la función queda apagada y el comportamiento de la
 *     tienda es idéntico al de antes.
 */
class TestBuyerAccessHelper
{
    /** Aviso cuando faltan las tablas de empresa-api (tienda nueva con empresa vieja). */
    const MENSAJE_SIN_ESQUEMA = 'Falta la tabla de autorizaciones del comprador de prueba (test_buyer_grants): actualizá el sistema (empresa) de este comercio primero.';

    /** Segundos de espera mínima entre dos actualizaciones de `last_used_at` del mismo grant. */
    const SEGUNDOS_ENTRE_USOS = 60;

    /** Segundos que se recuerda en la caché entre requests un «el esquema existe». */
    const SEGUNDOS_CACHE_ESQUEMA_PRESENTE = 300;

    /**
     * Segundos que se recuerda un «el esquema NO existe» (en la caché y en el memo del proceso). Un «existe» se
     * recuerda 300 s en la caché (`SEGUNDOS_CACHE_ESQUEMA_PRESENTE`) y, dentro del proceso, hasta que termine.
     * Un «desconocido» (la consulta falló) no se recuerda nunca.
     */
    const SEGUNDOS_RECUERDO_ESQUEMA_AUSENTE = 60;

    /** Estados posibles de `esquema_estado()`. */
    const ESQUEMA_EXISTE = 'existe';
    const ESQUEMA_NO_EXISTE = 'no_existe';
    const ESQUEMA_DESCONOCIDO = 'desconocido';

    /**
     * Memo de `esquema_disponible()` por par de nombres de tabla: `['clave' => ['existe' => bool, 'hasta' => int]]`.
     * La clave incluye los nombres porque los tests cambian `config('comprador_prueba.tabla_grants')`.
     *
     * @var array
     */
    protected static $memo_esquema = [];

    // ------------------------------------------------------------------------------------------
    // Esquema y reconocimiento
    // ------------------------------------------------------------------------------------------

    /**
     * Indica si las dos tablas (autorizaciones y auditoría) existen en la base.
     *
     * Atajo booleano de `esquema_estado()`: un estado DESCONOCIDO cuenta como «no disponible» para quien
     * sólo necesita saber si puede usar la función (comandos, auditoría de login). Quien decide un
     * acceso (middleware, login) tiene que usar `esquema_estado()` para no confundir «no existe» con
     * «no pude averiguarlo».
     *
     * @return bool true si la función está disponible.
     */
    public static function esquema_disponible()
    {
        return self::esquema_estado() === self::ESQUEMA_EXISTE;
    }

    /**
     * Clave de caché (y de memo) del estado del esquema para la base y las tablas configuradas AHORA.
     * Depende de la base y de los nombres, porque los tests cambian `config('comprador_prueba.tabla_grants')`.
     *
     * @return string|null  La clave en claro, o null si no hay conexión para saber la base.
     */
    public static function clave_de_cache_esquema()
    {
        try {
            $base = (string) DB::connection()->getDatabaseName();
        } catch (Throwable $excepcion) {
            return null;
        }

        return 'comprador_prueba:esquema:'.sha1($base.'|'.config('comprador_prueba.tabla_grants').'|'.config('comprador_prueba.tabla_eventos'));
    }

    /**
     * Estado del esquema: `existe`, `no_existe` (la consulta funcionó y faltan tablas) o `desconocido`
     * (la consulta falló: timeout, lock durante una migración, conexión caída).
     *
     * Sólo «existe» y «no existe» se recuerdan, y sólo la EXISTENCIA del esquema (nunca el estado de una
     * autorización: una revocación se evalúa siempre contra la base):
     *   1. memo en el proceso (`$memo_esquema`), que en PHP-FPM dura una request;
     *   2. caché compartida entre requests (`Cache`): 300 s si existe, 60 s si no existe (así una tienda
     *      que sigue corriendo mientras empresa-api actualiza el sistema empieza a usar la función sin
     *      reiniciarse).
     * «Desconocido» NUNCA se recuerda (se reintenta en la próxima request) y se deja un aviso en el log sin
     * datos sensibles. Si el store de caché falla se consulta directo.
     *
     * @return string  Una de las constantes `ESQUEMA_*`.
     */
    public static function esquema_estado()
    {
        $clave = self::clave_de_cache_esquema();

        // Sin conexión no se puede saber nada: desconocido (y se registra).
        if (is_null($clave)) {
            Log::warning('comprador de prueba: no se pudo determinar la base para verificar el esquema');

            return self::ESQUEMA_DESCONOCIDO;
        }

        // Nivel 1: respuesta recordada en el proceso, si sigue vigente.
        if (isset(self::$memo_esquema[$clave]) && (self::$memo_esquema[$clave]['existe'] || self::$memo_esquema[$clave]['hasta'] > time())) {
            return self::$memo_esquema[$clave]['existe'] ? self::ESQUEMA_EXISTE : self::ESQUEMA_NO_EXISTE;
        }

        // Nivel 2: caché entre requests (1 = existe, 0 = no existe). Un fallo del store no es un error.
        $recordado = null;
        try {
            $recordado = Cache::get($clave);
        } catch (Throwable $excepcion) {
            $recordado = null;
        }

        // El store puede devolver el entero como texto (Redis): se compara por valor, no por tipo.
        if (is_numeric($recordado) && in_array((int) $recordado, [0, 1], true)) {
            $existe = ((int) $recordado === 1);
        } else {
            $existe = self::existen_las_tablas([config('comprador_prueba.tabla_grants'), config('comprador_prueba.tabla_eventos')]);

            // La consulta falló: no se recuerda nada.
            if (is_null($existe)) {
                return self::ESQUEMA_DESCONOCIDO;
            }

            try {
                Cache::put($clave, $existe ? 1 : 0, $existe ? self::SEGUNDOS_CACHE_ESQUEMA_PRESENTE : self::SEGUNDOS_RECUERDO_ESQUEMA_AUSENTE);
            } catch (Throwable $excepcion) {
                // Sin caché se vuelve a consultar en la próxima request: más lento, igual de correcto.
            }
        }

        self::$memo_esquema[$clave] = [
            'existe' => $existe,
            'hasta'  => time() + self::SEGUNDOS_RECUERDO_ESQUEMA_AUSENTE,
        ];

        return $existe ? self::ESQUEMA_EXISTE : self::ESQUEMA_NO_EXISTE;
    }

    /**
     * Indica si un comprador (o una identidad) queda alcanzado por el cierre «no verificable»: cuando el
     * esquema es DESCONOCIDO sólo se cierra para el dominio de prueba; los demás pasan como siempre.
     *
     * @param  \App\Buyer|null  $buyer  Comprador a revisar (null = sin identidad).
     * @return bool
     */
    public static function es_de_prueba_por_email(?Buyer $buyer)
    {
        return !is_null($buyer) && self::es_email_de_prueba($buyer->email);
    }

    /**
     * Consulta puntual (una sola query, por nombre) de si TODAS las tablas indicadas existen en la base
     * actual. Evita `Schema::hasTable`, que en Laravel 10 lista todo `information_schema.tables`.
     *
     * @param  string[]  $tablas  Nombres de tabla (los de la configuración).
     * @return bool|null  true si existen todas; false si la consulta funcionó y falta alguna; null si la
     *                    consulta FALLÓ (no se sabe: el llamador no debe recordar ni suponer nada).
     */
    protected static function existen_las_tablas(array $tablas)
    {
        // Nombres sin repetir y marcadores `?` para el binding (los nombres nunca se concatenan en el SQL).
        $nombres = array_values(array_unique(array_filter($tablas, 'is_string')));
        if (count($nombres) === 0) {
            return false;
        }

        try {
            $marcadores = implode(', ', array_fill(0, count($nombres), '?'));
            $filas = DB::select(
                'select count(distinct table_name) as total from information_schema.tables where table_schema = database() and table_name in ('.$marcadores.')',
                $nombres
            );

            return (int) $filas[0]->total === count($nombres);
        } catch (Throwable $excepcion) {
            // No se sabe: se avisa (sin nombres de tabla ni datos) y se devuelve null.
            Log::warning('comprador de prueba: falló la consulta del esquema ('.get_class($excepcion).')');

            return null;
        }
    }

    /**
     * Indica si un email lleva el dominio reservado de los compradores de prueba.
     *
     * @param  mixed  $email  Email a revisar (cualquier cosa que no sea texto da false).
     * @return bool
     */
    public static function es_email_de_prueba($email)
    {
        if (!is_string($email) || $email === '') {
            return false;
        }

        $dominio = strtolower(config('comprador_prueba.dominio_email'));

        return substr(strtolower(trim($email)), -strlen($dominio)) === $dominio;
    }

    /**
     * La autorización más nueva de un comprador (vigente o no), o null si nunca tuvo.
     *
     * @param  \App\Buyer  $buyer
     * @return \App\TestBuyerGrant|null
     */
    public static function ultimo_grant(Buyer $buyer)
    {
        return TestBuyerGrant::where('buyer_id', $buyer->id)->orderByDesc('id')->first();
    }

    /**
     * Indica si un comprador es «de prueba»: lleva el dominio reservado O tiene alguna autorización.
     *
     * Las dos marcas a propósito: si alguien copia la base sin la tabla de autorizaciones, el comprador
     * sigue siendo de prueba por su email y, sin autorización, no entra.
     *
     * @param  \App\Buyer                   $buyer
     * @param  \App\TestBuyerGrant|null     $grant  Su última autorización (ya consultada).
     * @return bool
     */
    public static function es_de_prueba(Buyer $buyer, $grant)
    {
        return !is_null($grant) || self::es_email_de_prueba($buyer->email);
    }

    /**
     * Estado de la autorización de un comprador respecto de su comercio actual.
     *
     * @param  \App\Buyer                $buyer
     * @param  \App\TestBuyerGrant|null  $grant  Su última autorización.
     * @return string  `vigente`, `sin_autorizacion`, `revocado`, `otro_comercio` o `vencido`.
     */
    public static function estado_de_autorizacion(Buyer $buyer, $grant)
    {
        if (is_null($grant)) {
            return 'sin_autorizacion';
        }

        if (!is_null($grant->revoked_at)) {
            return 'revocado';
        }

        // La autorización es de un comercio: si el comprador ya no es de ese comercio, no sirve.
        if ((int) $grant->owner_id !== (int) $buyer->user_id) {
            return 'otro_comercio';
        }

        // Sin fecha de vencimiento se considera vencida (falla cerrada): el alta siempre pone una.
        if (is_null($grant->expires_at) || $grant->expires_at->lte(Carbon::now())) {
            return 'vencido';
        }

        return 'vigente';
    }

    /**
     * La autorización vigente de un comprador, o null si no tiene.
     *
     * @param  \App\Buyer  $buyer
     * @return \App\TestBuyerGrant|null
     */
    public static function grant_vigente(Buyer $buyer)
    {
        $grant = self::ultimo_grant($buyer);

        return self::estado_de_autorizacion($buyer, $grant) === 'vigente' ? $grant : null;
    }

    /**
     * Compradores que una request pone en juego, sin duplicados: el de la sesión (guard `buyer`, que
     * incluye la cookie «recordarme»), la identidad de checkout y los que lleven el email de prueba
     * que viaja en la request (recuperar clave, registro, checkout de invitado).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Support\Collection  Compradores (`App\Buyer`) indexados por id.
     */
    public static function compradores_de_la_request(Request $request)
    {
        // Compradores encontrados, indexados por id para no repetirlos.
        $compradores = collect();

        // 1. El de la sesión (o el que reabre la cookie «recordarme»).
        $de_la_sesion = Auth::guard('buyer')->user();
        if ($de_la_sesion instanceof Buyer) {
            $compradores->put($de_la_sesion->id, $de_la_sesion);
        }

        // 2. La identidad de checkout (sin login) que dejó POST /api/buyer en la sesión.
        $de_checkout = session()->get('checkout_buyer_id');
        if (!is_null($de_checkout) && is_numeric($de_checkout) && !$compradores->has((int) $de_checkout)) {
            $comprador_de_checkout = Buyer::find((int) $de_checkout);
            if (!is_null($comprador_de_checkout)) {
                $compradores->put($comprador_de_checkout->id, $comprador_de_checkout);
            }
        }

        // 3. Los del email de prueba que trae la request (en cualquier comercio).
        $email = $request->input('email');
        if (self::es_email_de_prueba($email)) {
            foreach (Buyer::where('email', trim($email))->get() as $por_email) {
                if (!$compradores->has($por_email->id)) {
                    $compradores->put($por_email->id, $por_email);
                }
            }
        }

        return $compradores;
    }

    /**
     * Indica si la request trae un email de prueba que no corresponde a ningún comprador existente.
     *
     * Sirve para cerrar la puerta de escritura (registro, recuperar clave) con direcciones del dominio
     * reservado que todavía no existen.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return bool
     */
    public static function trae_email_de_prueba_inexistente(Request $request)
    {
        $email = $request->input('email');

        return self::es_email_de_prueba($email) && !Buyer::where('email', trim($email))->exists();
    }

    // ------------------------------------------------------------------------------------------
    // Reglas por request (las usa el middleware)
    // ------------------------------------------------------------------------------------------

    /**
     * Comercio que nombra la request (parámetro de ruta `commerce_id` o input `commerce_id`), o null.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return int|null
     */
    public static function comercio_de_la_request(Request $request)
    {
        $de_la_ruta = $request->route('commerce_id');
        $crudo = !is_null($de_la_ruta) ? $de_la_ruta : $request->input('commerce_id');

        return (is_scalar($crudo) && is_numeric($crudo)) ? (int) $crudo : null;
    }

    /**
     * Indica si la request es de LECTURA pura: método GET/HEAD/OPTIONS y fuera de la lista de GET que
     * escriben. Todo lo demás sólo pasa si la ruta está en la lista blanca.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return bool  true si el comprador de prueba puede hacerla.
     */
    public static function request_permitida(Request $request)
    {
        // GET que escribe (favoritos, vistos, mensajes leídos): se trata como una escritura.
        $es_get_que_escribe = $request->is(...config('comprador_prueba.rutas_get_que_escriben', []));

        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return !$es_get_que_escribe;
        }

        return $request->is(...config('comprador_prueba.rutas_permitidas', []));
    }

    /**
     * Indica si la request es de las que se aceptan en silencio (seguimiento de comportamiento).
     *
     * @param  \Illuminate\Http\Request  $request
     * @return bool
     */
    public static function request_ignorada(Request $request)
    {
        return $request->isMethod('POST') && $request->is(...config('comprador_prueba.rutas_ignoradas', []));
    }

    /**
     * Corta la sesión del comprador: logout del guard, sesión invalidada y token CSRF nuevo.
     *
     * @return void
     */
    public static function cortar_sesion()
    {
        Auth::guard('buyer')->logout();

        try {
            session()->invalidate();
            session()->regenerateToken();
        } catch (Throwable $excepcion) {
            // Sin sesión no hay nada que invalidar.
        }
    }

    /**
     * Anota el uso de una autorización como mucho una vez por minuto (`last_used_at`).
     *
     * @param  \App\TestBuyerGrant  $grant
     * @return void
     */
    public static function marcar_uso(TestBuyerGrant $grant)
    {
        if (!is_null($grant->last_used_at) && (time() - $grant->last_used_at->timestamp) < self::SEGUNDOS_ENTRE_USOS) {
            return;
        }

        try {
            TestBuyerGrant::where('id', $grant->id)->update(['last_used_at' => Carbon::now()]);
        } catch (Throwable $excepcion) {
            // Anotar el uso nunca debe tirar la request.
            Log::warning('comprador de prueba: no se pudo anotar last_used_at del grant '.$grant->id);
        }
    }

    // ------------------------------------------------------------------------------------------
    // Auditoría
    // ------------------------------------------------------------------------------------------

    /**
     * Escribe un evento de auditoría. NUNCA recibe contraseñas, hashes, tokens ni cookies: sólo un
     * motivo corto o «MÉTODO ruta» en `$detalle`.
     *
     * @param  string                    $evento   autorizado, login, login_denegado, otro_comercio,
     *                                             accion_bloqueada, sesion_cortada o revocado.
     * @param  \App\TestBuyerGrant|null  $grant    Autorización involucrada (o null).
     * @param  \App\Buyer|null           $buyer    Comprador involucrado (o null).
     * @param  string|null               $detalle  Motivo corto (se recorta a 255).
     * @param  \Illuminate\Http\Request|null $request  Request de origen (IP y user agent); null en consola.
     * @return \App\TestBuyerAuditEvent
     */
    public static function auditar($evento, $grant = null, $buyer = null, $detalle = null, $request = null)
    {
        // El comercio es el de la autorización; sin autorización, el del comprador.
        $owner_id = !is_null($grant) ? $grant->owner_id : (!is_null($buyer) ? $buyer->user_id : null);

        return TestBuyerAuditEvent::create([
            'grant_id'   => !is_null($grant) ? $grant->id : null,
            'owner_id'   => $owner_id,
            'buyer_id'   => !is_null($buyer) ? $buyer->id : null,
            'event'      => Str::limit($evento, 40, ''),
            'detail'     => is_null($detalle) ? null : Str::limit($detalle, 255, ''),
            'ip'         => $request ? Str::limit((string) $request->ip(), 45, '') : null,
            'user_agent' => $request && $request->userAgent() ? Str::limit($request->userAgent(), 255, '') : null,
        ]);
    }

    /**
     * Igual que `auditar()` pero sin tirar nunca: si la auditoría falla, la decisión de seguridad que
     * ya se tomó (denegar) se mantiene y sólo se deja un aviso sin datos sensibles en el log.
     *
     * @param  string                    $evento
     * @param  \App\TestBuyerGrant|null  $grant
     * @param  \App\Buyer|null           $buyer
     * @param  string|null               $detalle
     * @param  \Illuminate\Http\Request|null $request
     * @return void
     */
    public static function auditar_sin_romper($evento, $grant = null, $buyer = null, $detalle = null, $request = null)
    {
        try {
            self::auditar($evento, $grant, $buyer, $detalle, $request);
        } catch (Throwable $excepcion) {
            Log::warning('comprador de prueba: no se pudo auditar el evento '.$evento);
        }
    }

    // ------------------------------------------------------------------------------------------
    // Login
    // ------------------------------------------------------------------------------------------

    /**
     * Decide si un comprador que ACABA de autenticarse con éxito puede quedarse con la sesión.
     *
     * Un comprador común pasa sin cambios. Uno de prueba pasa sólo con autorización vigente (audita
     * `login`); si no, se corta la sesión y se audita `login_denegado` con `no_vigente`.
     *
     * @param  \App\Buyer                $buyer
     * @param  \Illuminate\Http\Request  $request
     * @return bool  true si el login sigue; false si hay que contestar 403.
     */
    public static function permitir_login(Buyer $buyer, Request $request)
    {
        $estado_del_esquema = self::esquema_estado();

        // No se pudo verificar el esquema: falla CERRADA sólo para el dominio de prueba (el que usa `crear`);
        // los compradores comunes no pagan un error transitorio.
        if ($estado_del_esquema === self::ESQUEMA_DESCONOCIDO) {
            if (!self::es_de_prueba_por_email($buyer)) {
                return true;
            }

            self::cortar_sesion();
            self::auditar_sin_romper('login_denegado', null, $buyer, 'no_verificable', $request);

            return false;
        }

        if ($estado_del_esquema !== self::ESQUEMA_EXISTE) {
            return true;
        }

        $grant = self::ultimo_grant($buyer);

        if (!self::es_de_prueba($buyer, $grant)) {
            return true;
        }

        if (self::estado_de_autorizacion($buyer, $grant) !== 'vigente') {
            self::cortar_sesion();
            self::auditar_sin_romper('login_denegado', $grant, $buyer, 'no_vigente', $request);

            return false;
        }

        self::auditar_sin_romper('login', $grant, $buyer, null, $request);
        self::marcar_uso($grant);

        return true;
    }

    /**
     * Audita un login fallido de un email de prueba (clave mala o comercio equivocado). Con un email
     * común no hace nada. Nunca registra la contraseña intentada ni el email.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return void
     */
    public static function auditar_login_fallido(Request $request)
    {
        $email = $request->input('email');

        if (!self::esquema_disponible() || !self::es_email_de_prueba($email)) {
            return;
        }

        try {
            // Comercio al que intentó entrar y compradores de prueba con ese email (en cualquier comercio).
            $comercio_pedido = is_numeric($request->input('commerce_id')) ? (int) $request->input('commerce_id') : null;
            $compradores = Buyer::where('email', trim($email))->get();

            if ($compradores->isEmpty()) {
                self::auditar('login_denegado', null, null, 'credenciales', $request);

                return;
            }

            foreach ($compradores as $comprador) {
                // Si el comprador existe en OTRO comercio, el intento es de aislamiento; si no, es una clave mala.
                $detalle = ((int) $comprador->user_id === $comercio_pedido) ? 'credenciales' : 'otro_comercio';
                self::auditar('login_denegado', self::ultimo_grant($comprador), $comprador, $detalle, $request);
            }
        } catch (Throwable $excepcion) {
            Log::warning('comprador de prueba: no se pudo auditar un login fallido');
        }
    }

    // ------------------------------------------------------------------------------------------
    // Operaciones de los comandos
    // ------------------------------------------------------------------------------------------

    /**
     * Crea un comprador de prueba con su autorización y escribe la credencial en un archivo 0600.
     *
     * Valida TODO antes de escribir nada; si algo falla después, deshace la base y borra el archivo.
     * La contraseña sale únicamente en el archivo: el retorno no la incluye.
     *
     * @param  mixed   $comercio_id      Id del comercio dueño (users.id con owner_id nulo).
     * @param  mixed   $autorizado_por   Quién da la autorización (obligatorio, hasta 80 caracteres).
     * @param  mixed   $motivo           Para qué (obligatorio, hasta 255 caracteres).
     * @param  mixed   $dias             Vigencia en días (1..dias_maximo); null = por defecto.
     * @param  mixed   $salida           Ruta ABSOLUTA, fuera de base_path(), que no exista.
     * @return array   ['grant_id', 'buyer_id', 'email', 'expires_at', 'archivo']
     *
     * @throws \InvalidArgumentException  Si un dato no cumple (mensaje en español, sin secretos).
     * @throws \RuntimeException          Si no se pudo escribir la credencial.
     */
    public static function crear($comercio_id, $autorizado_por, $motivo, $dias, $salida)
    {
        // Datos normalizados.
        $autorizado_por = is_string($autorizado_por) ? trim($autorizado_por) : '';
        $motivo = is_string($motivo) ? trim($motivo) : '';
        $dias_maximo = (int) config('comprador_prueba.dias_maximo');

        if ($autorizado_por === '' || mb_strlen($autorizado_por) > 80) {
            throw new InvalidArgumentException('Falta --autorizado-por (quién autoriza, hasta 80 caracteres).');
        }
        if ($motivo === '' || mb_strlen($motivo) > 255) {
            throw new InvalidArgumentException('Falta --motivo (para qué, hasta 255 caracteres).');
        }

        if (is_null($dias) || $dias === '') {
            $dias = (int) config('comprador_prueba.dias_por_defecto');
        }
        if (!is_numeric($dias) || (int) $dias != $dias || (int) $dias < 1 || (int) $dias > $dias_maximo) {
            throw new InvalidArgumentException('--dias tiene que ser un entero entre 1 y '.$dias_maximo.'.');
        }
        $dias = (int) $dias;

        // El comercio: dueño (no empleado) y con tienda configurada.
        $comercio = (is_numeric($comercio_id) && (int) $comercio_id > 0) ? User::find((int) $comercio_id) : null;
        if (is_null($comercio) || !is_null($comercio->owner_id)) {
            throw new InvalidArgumentException('El comercio no existe o no es un dueño (los empleados no tienen tienda).');
        }
        if (!OnlineConfiguration::where('user_id', $comercio->id)->exists()) {
            throw new InvalidArgumentException('El comercio no tiene la tienda online configurada.');
        }

        $archivo = self::validar_ruta_de_salida($salida);

        // Contraseña aleatoria de 32 bytes en base64 seguro para URL (43 caracteres).
        $password = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        // Indica si este proceso llegó a crear el archivo (para borrarlo si algo falla después).
        $archivo_creado = false;

        try {
            return DB::transaction(function () use ($comercio, $autorizado_por, $motivo, $dias, $archivo, $password, &$archivo_creado) {
                $buyer = Buyer::create([
                    'num'               => self::proximo_num_de_comprador($comercio->id),
                    'name'              => config('comprador_prueba.nombre_comprador'),
                    'surname'           => config('comprador_prueba.apellido_comprador'),
                    'email'             => 'cp-'.$comercio->id.'-'.bin2hex(random_bytes(8)).config('comprador_prueba.dominio_email'),
                    'password'          => bcrypt($password),
                    'user_id'           => $comercio->id,
                    'isVerified'        => 1,
                    'email_verified_at' => Carbon::now(),
                ]);

                $vence = Carbon::now()->addDays($dias);

                $grant = TestBuyerGrant::create([
                    'owner_id'      => $comercio->id,
                    'buyer_id'      => $buyer->id,
                    'authorized_by' => $autorizado_por,
                    'reason'        => $motivo,
                    'expires_at'    => $vence,
                ]);

                self::auditar('autorizado', $grant, $buyer, 'dias='.$dias);

                self::escribir_credencial($archivo, [
                    'owner_id'      => (int) $comercio->id,
                    'grant_id'      => (int) $grant->id,
                    'email'         => $buyer->email,
                    'password'      => $password,
                    'expires_at'    => $vence->toIso8601String(),
                    'tienda_api_url' => (string) config('app.url'),
                ]);
                $archivo_creado = true;

                return [
                    'grant_id'   => (int) $grant->id,
                    'buyer_id'   => (int) $buyer->id,
                    'email'      => $buyer->email,
                    'expires_at' => $vence->toDateTimeString(),
                    'archivo'    => $archivo,
                ];
            });
        } catch (Throwable $excepcion) {
            // Si el archivo se llegó a escribir y la base no quedó, no se deja una credencial huérfana.
            if ($archivo_creado && is_file($archivo)) {
                @unlink($archivo);
            }

            throw $excepcion;
        }
    }

    /**
     * Valida la ruta donde se escribe la credencial: absoluta, en un directorio existente y escribible,
     * fuera de `base_path()` y sin un archivo (ni enlace) previo.
     *
     * @param  mixed  $salida  Ruta recibida por la línea de comandos.
     * @return string  La ruta tal cual, ya validada.
     *
     * @throws \InvalidArgumentException
     */
    protected static function validar_ruta_de_salida($salida)
    {
        if (!is_string($salida) || $salida === '' || $salida[0] !== '/') {
            throw new InvalidArgumentException('--salida tiene que ser una ruta absoluta.');
        }

        // Directorio real (resuelve `..` y enlaces) para compararlo con el repo.
        $directorio = realpath(dirname($salida));
        $raiz_del_repo = realpath(base_path());

        if ($directorio === false || !is_dir($directorio) || !is_writable($directorio)) {
            throw new InvalidArgumentException('El directorio de --salida no existe o no se puede escribir.');
        }
        if ($raiz_del_repo !== false && ($directorio === $raiz_del_repo || strpos($directorio.'/', $raiz_del_repo.'/') === 0)) {
            throw new InvalidArgumentException('--salida no puede estar dentro del repositorio de la tienda.');
        }
        if (file_exists($salida) || is_link($salida)) {
            throw new InvalidArgumentException('--salida ya existe: no se pisa una credencial.');
        }

        return $salida;
    }

    /**
     * Escribe el JSON de la credencial con permisos 0600 desde su creación (umask 077 y apertura
     * exclusiva: si el archivo apareciera en el medio, falla en lugar de pisarlo).
     *
     * @param  string  $archivo  Ruta ya validada.
     * @param  array   $credencial  Contenido (incluye la contraseña).
     * @return void
     *
     * @throws \RuntimeException
     */
    protected static function escribir_credencial($archivo, array $credencial)
    {
        // umask restrictiva sólo durante la creación.
        $umask_anterior = umask(0077);
        $manejador = @fopen($archivo, 'x');
        umask($umask_anterior);

        if ($manejador === false) {
            throw new RuntimeException('No se pudo crear el archivo de credencial.');
        }

        @chmod($archivo, 0600);
        $escrito = fwrite($manejador, json_encode($credencial, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        fclose($manejador);

        if ($escrito === false) {
            @unlink($archivo);
            throw new RuntimeException('No se pudo escribir el archivo de credencial.');
        }
    }

    /**
     * Número correlativo del próximo comprador del comercio (misma regla que el registro).
     *
     * @param  int  $comercio_id
     * @return int
     */
    protected static function proximo_num_de_comprador($comercio_id)
    {
        $ultimo = DB::table('buyers')->where('user_id', $comercio_id)->orderBy('num', 'DESC')->first();

        return (is_null($ultimo) || is_null($ultimo->num)) ? 1 : $ultimo->num + 1;
    }

    /**
     * Revoca autorizaciones: marca quién y por qué, rota la contraseña y el «recordarme» del comprador
     * (valores aleatorios que no se guardan en ningún lado) y audita. Es idempotente: una autorización
     * ya revocada no se toca ni duplica el evento.
     *
     * @param  mixed   $grant_id     Id de la autorización (excluyente con `$comercio_id`).
     * @param  mixed   $comercio_id  Revoca las vigentes de ese comercio (excluyente con `$grant_id`).
     * @param  mixed   $por          Quién revoca (obligatorio, hasta 80 caracteres).
     * @param  mixed   $motivo       Por qué (obligatorio, hasta 255 caracteres).
     * @return int     Cantidad de autorizaciones que se revocaron ahora (0 si ya estaban revocadas).
     *
     * @throws \InvalidArgumentException
     */
    public static function revocar($grant_id, $comercio_id, $por, $motivo)
    {
        $por = is_string($por) ? trim($por) : '';
        $motivo = is_string($motivo) ? trim($motivo) : '';

        if ($por === '' || mb_strlen($por) > 80) {
            throw new InvalidArgumentException('Falta --por (quién revoca, hasta 80 caracteres).');
        }
        if ($motivo === '' || mb_strlen($motivo) > 255) {
            throw new InvalidArgumentException('Falta --motivo (por qué se revoca, hasta 255 caracteres).');
        }

        $con_grant = !is_null($grant_id) && $grant_id !== '';
        $con_comercio = !is_null($comercio_id) && $comercio_id !== '';
        if ($con_grant === $con_comercio) {
            throw new InvalidArgumentException('Indicá --grant=ID o --comercio=ID (uno de los dos).');
        }

        if ($con_grant) {
            $grants = TestBuyerGrant::where('id', is_numeric($grant_id) ? (int) $grant_id : 0)->get();
            if ($grants->isEmpty()) {
                throw new InvalidArgumentException('No existe esa autorización.');
            }
        } else {
            $grants = TestBuyerGrant::where('owner_id', is_numeric($comercio_id) ? (int) $comercio_id : 0)->get();
        }

        // Cantidad revocada en esta corrida.
        $revocadas = 0;

        foreach ($grants as $grant) {
            if (!is_null($grant->revoked_at)) {
                continue;
            }

            DB::transaction(function () use ($grant, $por, $motivo) {
                $grant->revoked_at = Carbon::now();
                $grant->revoked_by = $por;
                $grant->revoke_reason = $motivo;
                $grant->save();

                // Rota la contraseña y el «recordarme»: la credencial del archivo y las cookies viejas dejan de servir.
                Buyer::where('id', $grant->buyer_id)->update([
                    'password'       => bcrypt(Str::random(64)),
                    'remember_token' => Str::random(60),
                ]);

                self::auditar('revocado', $grant, Buyer::find($grant->buyer_id), $motivo);
            });

            $revocadas++;
        }

        return $revocadas;
    }

    /**
     * Filas del listado de autorizaciones, sin ningún secreto.
     *
     * @param  mixed  $comercio_id  Si viene, sólo ese comercio.
     * @return array  Filas `[grant, comercio, email, estado, vence, ultimo_uso, ultimos_eventos]` (las 200 más nuevas).
     */
    public static function listar($comercio_id = null)
    {
        $consulta = TestBuyerGrant::orderByDesc('id')->limit(200);
        if (!is_null($comercio_id) && $comercio_id !== '') {
            $consulta->where('owner_id', is_numeric($comercio_id) ? (int) $comercio_id : 0);
        }

        $filas = [];

        foreach ($consulta->get() as $grant) {
            $buyer = Buyer::find($grant->buyer_id);
            $estado = is_null($buyer) ? 'sin comprador' : str_replace('_', ' ', self::estado_de_autorizacion($buyer, $grant));

            $ultimos = TestBuyerAuditEvent::where('grant_id', $grant->id)->orderByDesc('id')->limit(3)->pluck('event')->all();

            $filas[] = [
                'grant'           => $grant->id,
                'comercio'        => $grant->owner_id,
                'email'           => is_null($buyer) ? '-' : $buyer->email,
                'estado'          => $estado,
                'vence'           => is_null($grant->expires_at) ? '-' : $grant->expires_at->toDateTimeString(),
                'ultimo_uso'      => is_null($grant->last_used_at) ? '-' : $grant->last_used_at->toDateTimeString(),
                'ultimos_eventos' => implode(', ', $ultimos),
            ];
        }

        return $filas;
    }

    /**
     * Indica si este proceso puede crear los comercios de ejemplo: entorno `local` o `testing` Y una
     * base cuyo nombre contenga «test».
     *
     * @return bool
     */
    public static function entorno_permite_fixtures()
    {
        $entorno_ok = app()->environment(['local', 'testing']);
        $base = (string) DB::connection()->getDatabaseName();

        return $entorno_ok && stripos($base, 'test') !== false;
    }

    /**
     * Crea dos comercios sintéticos (A y B) con tienda y dos artículos cada uno: uno disponible (stock 5)
     * y uno agotado (stock 0). Sólo en entorno de prueba (ver `entorno_permite_fixtures()`).
     *
     * @return array  `['comercios' => [['etiqueta', 'id', 'categoria_id', 'articulos' => ['disponible' => [...], 'agotado' => [...]]]]]`
     *
     * @throws \RuntimeException  Si el entorno o la base no son de prueba (no toca nada).
     */
    public static function fixtures_locales()
    {
        if (!self::entorno_permite_fixtures()) {
            throw new RuntimeException('Las fixtures sólo se crean en entorno local/testing y con una base de prueba (nombre con «test»).');
        }

        return DB::transaction(function () {
            // Resultado por comercio.
            $comercios = [];

            // Tipo de precio online válido, compartido por los dos comercios (catálogo global).
            $tipo_de_precio_id = self::tipo_de_precio_online_para_fixtures();

            foreach (['A', 'B'] as $etiqueta) {
                $comercio = User::create([
                    'name'     => 'Comercio de prueba '.$etiqueta,
                    'email'    => 'comercio-prueba-'.strtolower($etiqueta).'-'.Str::random(10).'@test.local',
                    'password' => bcrypt(Str::random(32)),
                    'status'   => 'commerce',
                ]);

                OnlineConfiguration::create([
                    'user_id'                      => $comercio->id,
                    // Sin este campo la SPA real rompe en puede_ver_precios (TypeError al leer .slug de
                    // un tipo nulo) y la ficha sale sin precio ni botones.
                    'online_price_type_id'         => $tipo_de_precio_id,
                    'show_articles_without_images' => 1,
                    'show_articles_without_stock'  => 1,
                ]);

                $categoria = Category::create(['name' => 'Categoria de prueba '.$etiqueta, 'user_id' => $comercio->id]);

                $articulos = [];
                foreach (['disponible' => ['Artículo disponible de prueba', 5], 'agotado' => ['Artículo agotado de prueba', 0]] as $clave => $datos) {
                    $articulo = Article::create([
                        'name'        => $datos[0],
                        'slug'        => Str::slug($datos[0]).'-'.Str::random(8),
                        'user_id'     => $comercio->id,
                        'category_id' => $categoria->id,
                        'status'      => 'active',
                        'online'      => 1,
                        'stock'       => $datos[1],
                        'final_price' => 100,
                    ]);
                    $articulos[$clave] = ['id' => $articulo->id, 'slug' => $articulo->slug, 'stock' => $datos[1]];
                }

                $comercios[] = [
                    'etiqueta'     => $etiqueta,
                    'id'           => $comercio->id,
                    'categoria_id' => $categoria->id,
                    'articulos'    => $articulos,
                ];
            }

            return ['comercios' => $comercios];
        });
    }

    /**
     * Devuelve el id del tipo de precio online «all» (todos ven los precios), creándolo si el catálogo
     * global `online_price_types` no lo tiene (base de prueba sin sembrar). Sólo la llama
     * `fixtures_locales()`, que ya exige entorno y base de prueba; nunca se usa en producción.
     *
     * @return int  Id del tipo de precio existente o recién creado.
     */
    protected static function tipo_de_precio_online_para_fixtures()
    {
        $tipo_id = OnlinePriceType::where('slug', 'all')->value('id');

        if (is_null($tipo_id)) {
            // El modelo no declara $fillable (y no se toca): se inserta directo en la tabla.
            $tipo_id = DB::table('online_price_types')->insertGetId([
                'name'       => 'Todos',
                'slug'       => 'all',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $tipo_id;
    }
}
