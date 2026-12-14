<?php

namespace App\Http\Controllers;

use App\Jobs\EnviarEventoMetaJob;
use App\Services\Meta\MetaConversionesTiendaService;
use Illuminate\Http\Request;

/**
 * Relé de los eventos del píxel de Meta (misión meta-campanas-agente, ETAPA E2).
 *
 * El SPA manda cada ViewContent, AddToCart e InitiateCheckout dos veces: con `fbq` (navegador) y acá, con el
 * mismo `event_id`, para que la API de conversiones lo reciba aunque un bloqueador de anuncios frene el píxel. Meta
 * deduplica por nombre de evento + event_id (ventana de 48 horas).
 *
 * El navegador lo manda con `navigator.sendBeacon` y un Blob `text/plain;charset=UTF-8` (sin preflight de CORS y
 * sin X-XSRF-TOKEN: la ruta está en `VerifyCsrfToken::$except`), por eso el cuerpo se lee crudo y se decodifica
 * como JSON sin mirar el Content-Type.
 *
 * Qué NO hace: no acepta Purchase (422). Un Purchase falso desde el navegador inflaría la medición y las
 * audiencias de compra; el único Purchase sale del servidor con el pedido real.
 */
class MetaEventosController extends Controller
{
    /**
     * Recibe un evento del navegador y, si el comercio tiene el envío configurado, lo encola para mandarlo a Meta.
     *
     * Responde 202 `{ok:true}` siempre que el formato sea válido (también si el comercio no tiene píxel, token o
     * los eventos prendidos: el navegador no tiene por qué enterarse) y 422 `{error}` si el formato no es válido.
     *
     * @param \Illuminate\Http\Request $request Cuerpo JSON (o text/plain con JSON): ver E2.3 del PLAN.
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        $datos = $this->leer_cuerpo($request);

        // Comercio: entero positivo.
        $commerce_id = isset($datos['commerce_id']) && is_numeric($datos['commerce_id']) ? (int) $datos['commerce_id'] : 0;

        if ($commerce_id <= 0) {
            return response()->json(['error' => 'commerce_id inválido'], 422);
        }

        // Sólo los tres eventos que nacen en el navegador. Un Purchase (o cualquier otro) se rechaza.
        $nombre = isset($datos['event_name']) && is_string($datos['event_name']) ? $datos['event_name'] : '';

        if (!in_array($nombre, MetaConversionesTiendaService::EVENTOS_DEL_NAVEGADOR, true)) {
            return response()->json(['error' => 'Evento no permitido: sólo ViewContent, AddToCart e InitiateCheckout'], 422);
        }

        // Id del evento: es la clave de deduplicación con el fbq, así que tiene que existir y ser razonable.
        $event_id = isset($datos['event_id']) && is_string($datos['event_id']) ? $datos['event_id'] : '';

        if ($event_id === '' || mb_strlen($event_id) > 80 || !preg_match('/^[A-Za-z0-9_.:-]+$/', $event_id)) {
            return response()->json(['error' => 'event_id inválido'], 422);
        }

        // Si el comercio no tiene el envío configurado no hay nada que mandar: se responde igual.
        if (!(new MetaConversionesTiendaService())->hay_envio_configurado($commerce_id)) {
            return response()->json(['ok' => true], 202);
        }

        $evento = [
            'event_name'       => $nombre,
            'event_id'         => $event_id,
            'event_source_url' => MetaConversionesTiendaService::texto_acotado(isset($datos['event_source_url']) ? $datos['event_source_url'] : null, 500),
            'fbp'              => MetaConversionesTiendaService::texto_acotado(isset($datos['fbp']) ? $datos['fbp'] : null, 100),
            'fbc'              => MetaConversionesTiendaService::texto_acotado(isset($datos['fbc']) ? $datos['fbc'] : null, 200),
            // La IP y el user agent son los del navegador que hace este POST: se capturan ahora, no en el job.
            'ip'               => $request->ip(),
            'user_agent'       => MetaConversionesTiendaService::texto_acotado($request->userAgent(), 500),
            'custom_data'      => $this->depurar_custom_data(isset($datos['custom_data']) ? $datos['custom_data'] : null),
        ];

        try {
            EnviarEventoMetaJob::dispatchAfterResponse($commerce_id, EnviarEventoMetaJob::TIPO_EVENTO_DEL_NAVEGADOR, $evento);
        } catch (\Throwable $ignorado) {
            // El navegador no depende de que el envío a Meta se encole.
        }

        return response()->json(['ok' => true], 202);
    }

    /**
     * Lee el cuerpo como JSON sin importar el Content-Type (el sendBeacon manda text/plain).
     *
     * @param \Illuminate\Http\Request $request
     * @return array El cuerpo decodificado; vacío si no es un JSON de objeto.
     */
    private function leer_cuerpo(Request $request)
    {
        $decodificado = json_decode((string) $request->getContent(), true);

        if (is_array($decodificado)) {
            return $decodificado;
        }

        // Sin JSON crudo: por si llegó como formulario.
        return $request->all();
    }

    /**
     * Deja sólo los campos conocidos de `custom_data` y con el tipo que Meta espera: `content_ids` (lista de ids
     * como texto), `value` (número no negativo) y `currency` (sólo ARS).
     *
     * @param mixed $crudo El `custom_data` que mandó el navegador.
     * @return array El `custom_data` depurado (vacío si no vino nada usable).
     */
    private function depurar_custom_data($crudo)
    {
        if (!is_array($crudo)) {
            return [];
        }

        $limpio = [];

        // Ids de artículos: números enteros positivos, como texto, hasta 50.
        if (isset($crudo['content_ids']) && is_array($crudo['content_ids'])) {
            $ids = [];

            foreach ($crudo['content_ids'] as $id) {
                if (is_numeric($id) && (int) $id > 0) {
                    $ids[] = (string) (int) $id;
                }
            }

            if (!empty($ids)) {
                $limpio['content_ids']  = array_slice($ids, 0, 50);
                $limpio['content_type'] = 'product';
            }
        }

        if (isset($crudo['value']) && is_numeric($crudo['value']) && (float) $crudo['value'] >= 0) {
            $limpio['value']    = round((float) $crudo['value'], 2);
            $limpio['currency'] = MetaConversionesTiendaService::MONEDA;
        }

        return $limpio;
    }
}
