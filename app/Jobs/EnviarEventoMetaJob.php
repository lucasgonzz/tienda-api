<?php

namespace App\Jobs;

use App\Services\Meta\MetaConversionesTiendaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Manda un evento a la API de conversiones de Meta DESPUÉS de la respuesta HTTP (misión meta-campanas-agente, E2).
 *
 * Se despacha con `dispatchAfterResponse()`: el comprador no espera el viaje a Meta. Mismo molde que
 * `AvisarPedidoAlAsistente` y `SendOrderEmails`: este Job NUNCA tira una excepción hacia arriba, porque corre
 * dentro de `Application::terminate()` (un `while` sin try/catch) y si escapara se llevaría puestos a los jobs que
 * van después (mails del pedido, aviso por broadcast).
 *
 * Recibe sólo escalares y arreglos simples (no modelos): el pedido o el evento se leen al correr.
 *
 * Privacidad del log: ni el token ni los datos del comprador. Lo que se loguea sale de
 * `MetaConversionesTiendaService`, que sólo deja ids, el nombre del evento y la clase de la excepción.
 */
class EnviarEventoMetaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Evento que nació en el navegador y llegó por el relé: `$datos` son los campos del evento. */
    const TIPO_EVENTO_DEL_NAVEGADOR = 'evento_del_navegador';

    /** Purchase del servidor: `$datos` es `['order_id' => int]`. */
    const TIPO_PURCHASE = 'purchase';

    /**
     * `users.id` del dueño de la tienda (de él salen el píxel y el token).
     *
     * @var int
     */
    public $commerce_id;

    /**
     * Qué hay que mandar: una de las constantes `TIPO_*`.
     *
     * @var string
     */
    public $tipo;

    /**
     * Los datos del evento (ver cada `TIPO_*`).
     *
     * @var array
     */
    public $datos;

    /**
     * Sin reintentos: un evento tardío ya no sirve y Meta deduplica por event_id los que se repitan.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * @param int $commerce_id `users.id` del dueño de la tienda.
     * @param string $tipo Una de las constantes `TIPO_*`.
     * @param array $datos Los datos del evento.
     */
    public function __construct($commerce_id, $tipo, array $datos)
    {
        $this->commerce_id = $commerce_id;
        $this->tipo        = $tipo;
        $this->datos       = $datos;
    }

    /**
     * Manda el evento. Nunca tira.
     *
     * @return void
     */
    public function handle()
    {
        try {
            $servicio = new MetaConversionesTiendaService();

            if ($this->tipo === self::TIPO_EVENTO_DEL_NAVEGADOR) {
                $servicio->enviar_evento_del_navegador($this->commerce_id, $this->datos);
            } elseif ($this->tipo === self::TIPO_PURCHASE) {
                $servicio->enviar_purchase_del_pedido($this->datos['order_id']);
            }
        } catch (\Throwable $e) {
            // Sólo la clase: el mensaje de una excepción de red podría traer la URL y nunca debe traer datos del comprador.
            Log::warning('EnviarEventoMetaJob: fallo inesperado al mandar el evento a Meta', [
                'commerce_id' => $this->commerce_id,
                'tipo'        => $this->tipo,
                'excepcion'   => get_class($e),
            ]);
        }
    }
}
