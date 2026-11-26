<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Helpers\TestBuyerAccessHelper;
use Closure;
use Illuminate\Http\Request;

/**
 * Corte por request del «comprador de prueba» (misión tiendas-comprador-prueba, 26/11/2026).
 *
 * Va en los grupos `web` (después de StartSession) y `api` (antes de TiendaActualizando). En CADA request
 * mira qué compradores pone en juego (sesión, «recordarme», identidad de checkout o un email de prueba) y,
 * si alguno es de prueba:
 *
 *   1. sin autorización vigente (revocada, vencida, de otro comercio o inexistente): corta la sesión,
 *      audita `sesion_cortada` y contesta 401 `acceso_de_prueba_no_vigente`;
 *   2. si la ruta escribe o dispara algo (pedidos, pagos, mensajes, mails) y no está en la lista blanca:
 *      audita `accion_bloqueada` y contesta 403 `comprador_de_prueba_solo_lectura`. El seguimiento de
 *      comportamiento se acepta en silencio (204);
 *   3. si la request nombra otro comercio que el de la autorización: audita `otro_comercio` y contesta
 *      403 `comprador_de_prueba_otro_comercio`.
 *
 * Para un comprador común no cambia nada. Si las tablas de empresa-api no existen, tampoco: la tienda se
 * comporta como antes de esta función. `POST /login` queda afuera (todavía no hay identidad): lo resuelve
 * `AuthController@login`. Toda la lógica vive en `TestBuyerAccessHelper`.
 */
class TestBuyerGuard
{
    /**
     * Aplica las reglas del comprador de prueba o deja pasar la request.
     *
     * @param  \Illuminate\Http\Request  $request  Request entrante.
     * @param  \Closure                  $next     Siguiente middleware.
     * @return mixed  La respuesta de corte o la del resto de la cadena.
     */
    public function handle(Request $request, Closure $next)
    {
        // Sin las tablas de empresa-api la función no existe: comportamiento de siempre.
        if (!TestBuyerAccessHelper::esquema_disponible()) {
            return $next($request);
        }

        // El login lo resuelve su controlador (antes de autenticarse no hay identidad que cortar).
        if ($request->isMethod('POST') && $request->is('login')) {
            return $next($request);
        }

        // Autorización vigente que se usó en esta request (para anotar el uso al final).
        $grant_usado = null;

        foreach (TestBuyerAccessHelper::compradores_de_la_request($request) as $buyer) {
            $grant = TestBuyerAccessHelper::ultimo_grant($buyer);

            // Un comprador común no se toca.
            if (!TestBuyerAccessHelper::es_de_prueba($buyer, $grant)) {
                continue;
            }

            // 1. Sin autorización vigente: sesión cortada.
            $estado = TestBuyerAccessHelper::estado_de_autorizacion($buyer, $grant);
            if ($estado !== 'vigente') {
                TestBuyerAccessHelper::cortar_sesion();
                TestBuyerAccessHelper::auditar_sin_romper('sesion_cortada', $grant, $buyer, $estado, $request);

                return $this->responder(401, 'acceso_de_prueba_no_vigente', 'La cuenta de prueba ya no está autorizada.');
            }

            // 2. Sólo lectura (más el carrito). Va antes que el chequeo de comercio porque algunas rutas GET que
            //    escriben (favoritos) chocan con la ruta de la ficha del artículo y su segmento numérico se lee
            //    como `commerce_id`: tienen que contestar «sólo lectura».
            if (!TestBuyerAccessHelper::request_permitida($request)) {
                // El seguimiento de comportamiento se acepta sin escribir ni auditar (llega cada pocos segundos).
                if (TestBuyerAccessHelper::request_ignorada($request)) {
                    return response('', 204);
                }

                return $this->bloquear_accion($request, $grant, $buyer);
            }

            // 3. Otro comercio que el de la autorización.
            $comercio_pedido = TestBuyerAccessHelper::comercio_de_la_request($request);
            if (!is_null($comercio_pedido) && $comercio_pedido !== (int) $grant->owner_id) {
                TestBuyerAccessHelper::auditar_sin_romper('otro_comercio', $grant, $buyer, 'comercio '.$comercio_pedido, $request);

                return $this->responder(403, 'comprador_de_prueba_otro_comercio', 'La cuenta de prueba no sirve en esta tienda.');
            }

            $grant_usado = $grant;
        }

        // Una dirección del dominio reservado que todavía no existe no puede usarse para escribir (registro, etc.).
        if (!TestBuyerAccessHelper::request_permitida($request) && TestBuyerAccessHelper::trae_email_de_prueba_inexistente($request)) {
            return $this->responder(403, 'comprador_de_prueba_solo_lectura', 'Cuenta de prueba: esta acción está deshabilitada (no se envían pedidos, pagos ni mensajes).');
        }

        if (!is_null($grant_usado)) {
            TestBuyerAccessHelper::marcar_uso($grant_usado);
        }

        return $next($request);
    }

    /**
     * Audita la acción bloqueada (sólo «MÉTODO ruta», sin query ni cuerpo) y contesta 403.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\TestBuyerGrant       $grant
     * @param  \App\Buyer                $buyer
     * @return \Illuminate\Http\JsonResponse
     */
    protected function bloquear_accion(Request $request, $grant, $buyer)
    {
        TestBuyerAccessHelper::auditar_sin_romper('accion_bloqueada', $grant, $buyer, $request->method().' '.ltrim($request->path(), '/'), $request);

        return $this->responder(403, 'comprador_de_prueba_solo_lectura', 'Cuenta de prueba: esta acción está deshabilitada (no se envían pedidos, pagos ni mensajes).');
    }

    /**
     * Respuesta JSON de corte con el código que tienda-spa y los tests reconocen.
     *
     * @param  int     $estado   Código HTTP.
     * @param  string  $codigo   Código de máquina (`codigo`).
     * @param  string  $mensaje  Texto para quien lo lea.
     * @return \Illuminate\Http\JsonResponse
     */
    protected function responder($estado, $codigo, $mensaje)
    {
        return response()->json(['codigo' => $codigo, 'message' => $mensaje], $estado);
    }
}
