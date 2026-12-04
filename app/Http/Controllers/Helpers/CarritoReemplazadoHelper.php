<?php

namespace App\Http\Controllers\Helpers;

use App\Cart;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Descarta el carrito que un carrito nuevo reemplaza (mision soporte-t179-m56, ticket #179).
 *
 * ── Por que existe ────────────────────────────────────────────────────────────────────────────
 *
 * Cuando el vendedor elige el cliente en el pago, tienda-spa reinicia el checkout conservando las
 * lineas pero soltando el `id` del carrito. El siguiente guardado hace POST y crea un carrito
 * nuevo identico; el anterior (mismas lineas, sin pedido) quedaba abierto y `CartController::lastCart`
 * lo devolvia al reabrir la tienda, con productos que el vendedor ya habia enviado como pedido.
 *
 * El SPA ahora manda en `POST /api/carts` el campo OPCIONAL `reemplaza_cart_id` con el id del carrito
 * que estaba editando. Este helper decide si el servidor puede borrarlo.
 *
 * ── Que NO hace ───────────────────────────────────────────────────────────────────────────────
 *
 * Nunca limpia por coincidencia de productos: un carrito con las mismas lineas pero que nadie
 * nombro es un carrito legitimo (el vendedor puede armar el mismo para otro cliente) y no se toca.
 * Solo se borra el que el SPA nombra, y solo si se cumplen TODAS las condiciones de descartar().
 *
 * Tampoco falla nunca por el campo: si algo no cierra, el carrito nuevo se crea igual y queda una
 * linea en el log con el motivo.
 */
class CarritoReemplazadoHelper
{
    /**
     * Borra el carrito que el nuevo reemplaza, si se puede.
     *
     * Condiciones (todas):
     *   - `$reemplaza_cart_id` es un entero positivo (numero o texto de digitos) y distinto del nuevo;
     *   - el carrito existe y es del mismo comercio (`user_id`) que el nuevo;
     *   - es de quien lo pide (`CartOwnershipHelper::puede`: sesion o comprador logueado);
     *   - no se envio como pedido (`order_id` nulo);
     *   - no tiene un pago en curso (`payment_id` vacio y, si existe la columna, sin preferencia de
     *     pago emitida).
     *
     * El borrado va en un savepoint propio: si algo revienta adentro, solo se deshace esto y el
     * carrito nuevo (que se guardo antes) sigue su camino.
     *
     * @param  \App\Cart  $nuevo  El carrito recien creado.
     * @param  mixed  $reemplaza_cart_id  Valor crudo del campo del request (puede ser cualquier cosa).
     * @return bool true si se borro un carrito, false si no (por cualquier motivo).
     */
    public static function descartar(Cart $nuevo, $reemplaza_cart_id)
    {
        $id = self::id_valido($reemplaza_cart_id);

        if (is_null($id)) {
            // Sin campo (null) no hay nada que decir; con un valor que no es un id se deja constancia.
            if (!is_null($reemplaza_cart_id)) {
                self::registrar_motivo('id_invalido', $nuevo, null);
            }
            return false;
        }

        if ($id === (int) $nuevo->id) {
            self::registrar_motivo('es_el_mismo_carrito', $nuevo, $id);
            return false;
        }

        try {
            return (bool) DB::transaction(function () use ($nuevo, $id) {
                // Candado: dos guardados a la vez no pueden borrar el mismo carrito dos veces.
                $viejo = Cart::lockForUpdate()->find($id);

                $motivo = self::motivo_para_no_borrar($nuevo, $viejo);

                if (!is_null($motivo)) {
                    self::registrar_motivo($motivo, $nuevo, $id);
                    return false;
                }

                // Mismo borrado que CartController@borrar_carrito: se desligan las lineas y se borra.
                $viejo->articles()->sync([]);
                $viejo->promociones_vinoteca()->sync([]);

                if (ComboEsquemaHelper::disponible()) {
                    $viejo->combos()->sync([]);
                }

                $viejo->delete();

                return true;
            });
        } catch (\Throwable $e) {
            // El campo es una ayuda: un error de base aca nunca puede impedir guardar el carrito.
            Log::warning('CarritoReemplazadoHelper: no se pudo descartar el carrito reemplazado', [
                'cart_nuevo'   => $nuevo->id,
                'cart_viejo'   => $id,
                'excepcion'    => get_class($e),
                'mensaje'      => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Convierte el valor crudo del request en un id entero positivo, o null si no lo es.
     *
     * Acepta enteros y texto de solo digitos ("12"). Rechaza texto, decimales, negativos, cero,
     * booleanos y arreglos.
     *
     * @param  mixed  $valor
     * @return int|null
     */
    private static function id_valido($valor)
    {
        if (is_string($valor) && ctype_digit($valor)) {
            $valor = (int) $valor;
        }

        return is_int($valor) && $valor > 0 ? $valor : null;
    }

    /**
     * Dice por que el carrito viejo NO se puede borrar; null si se puede.
     *
     * @param  \App\Cart  $nuevo
     * @param  \App\Cart|null  $viejo
     * @return string|null
     */
    private static function motivo_para_no_borrar(Cart $nuevo, $viejo)
    {
        if (is_null($viejo)) {
            return 'no_existe';
        }

        if ((int) $viejo->user_id !== (int) $nuevo->user_id) {
            return 'otro_comercio';
        }

        if (!CartOwnershipHelper::puede($viejo)) {
            return 'no_es_de_quien_lo_pide';
        }

        if (!is_null($viejo->order_id)) {
            return 'ya_tiene_pedido';
        }

        if (!empty($viejo->payment_id)) {
            return 'pago_en_curso';
        }

        if (ConsultaStockHelper::hay_columna('carts', 'preferencia_online_emitida') && $viejo->preferencia_online_emitida) {
            return 'pago_en_curso';
        }

        return null;
    }

    /**
     * Deja en el log el motivo por el que no se borro nada.
     *
     * @param  string  $motivo
     * @param  \App\Cart  $nuevo
     * @param  int|null  $id_viejo
     * @return void
     */
    private static function registrar_motivo($motivo, Cart $nuevo, $id_viejo)
    {
        Log::info('CarritoReemplazadoHelper: no se descarta el carrito indicado', [
            'motivo'     => $motivo,
            'cart_nuevo' => $nuevo->id,
            'cart_viejo' => $id_viejo,
        ]);
    }
}
