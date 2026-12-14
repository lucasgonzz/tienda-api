<?php

namespace App\Http\Controllers;

use App\Buyer;
use App\BuyerAddress;
use App\Cart;
use App\Combo;
use App\Http\Controllers\Helpers\AjustesDeClienteHelper;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\CartHelper;
use App\Http\Controllers\Helpers\CartStockNoticeHelper;
use App\Http\Controllers\Helpers\CatalogoPorListaHelper;
use App\Http\Controllers\Helpers\ComboEsquemaHelper;
use App\Http\Controllers\Helpers\ConsultaStockHelper;
use App\Http\Controllers\Helpers\ReservaStockWebHelper;
use App\Http\Controllers\Helpers\CartOwnershipHelper;
use App\Http\Controllers\Helpers\CuotasMercadoPagoHelper;
use App\Http\Controllers\Helpers\DireccionesEsquemaHelper;
use App\Http\Controllers\Helpers\EnvioCartHelper;
use App\Http\Controllers\Helpers\EnvioZonaPropiaHelper;
use App\Http\Controllers\Helpers\MessageHelper;
use App\Http\Controllers\Helpers\OrderHelper;
use App\Http\Controllers\Helpers\StringHelper;
use App\Http\Controllers\Helpers\TarjetaMercadoPagoHelper;
use App\Http\Controllers\Helpers\ZipnovaEsquemaHelper;
use App\Jobs\AvisarPedidoAlAsistente;
use App\Jobs\BroadcastOrderCreated;
use App\Jobs\SendOrderEmails;
use App\Order;
use App\PaymentMethod;
use App\Services\Meta\MetaConversionesTiendaService;
use App\Services\Andreani\AndreaniCotizadorService;
use App\Services\Envios\CotizadorDeEnviosService;
use App\Services\Zipnova\ZipnovaCotizadorService;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{

    /**
     * Lista paginada de pedidos del buyer autenticado.
     * Si no hay sesión de buyer activa (buyerId() === null), Eloquent convertiría
     * el where('buyer_id', null) en whereNull('buyer_id') y devolvería pedidos de
     * OTROS compradores (fuga de datos). Por eso se corta antes con un guard explícito.
     * @return \Illuminate\Http\JsonResponse ['orders' => paginación de Order, o estructura vacía si no hay sesión]
     */
    function index() {
        // ID del buyer autenticado (null si no hay sesión activa en el guard 'buyer')
        $buyer_id = $this->buyerId();

        // Guard: sin buyer autenticado no se ejecuta la query, se responde vacío directamente
        if (is_null($buyer_id)) {
            return response()->json(['orders' => ['data' => []]], 200);
        }

        $orders = Order::where('buyer_id', $buyer_id)
                        ->orderBy('created_at', 'DESC')
                        ->withAll();

        // El envío generado en Zipnova (estado, correo, seguimiento) para "Mis pedidos". Solo
        // cuando la tabla existe: la crea empresa-api y hay bases de clientes sin ella.
        if (ZipnovaEsquemaHelper::tabla_envios()) {
            $orders->with('envio');
        }

        $orders = $orders->paginate(6);
        return response()->json(['orders' => $orders], 200);
    }

    /**
     * Devuelve el pedido confirmado del buyer autenticado para un comercio.
     * Mismo guard que index()/current(): evita el whereNull('buyer_id') implícito
     * cuando no hay sesión de buyer activa.
     * @param int $commerce_id ID del comercio (user_id) al que pertenece el pedido
     * @return \Illuminate\Http\JsonResponse ['order' => Order|null]
     */
    function confirmed($commerce_id) {
        // ID del buyer autenticado (null si no hay sesión activa)
        $buyer_id = $this->buyerId();

        // Guard: sin buyer autenticado, nunca se ejecuta la query con buyer_id null
        if (is_null($buyer_id)) {
            return response()->json(['order' => null], 200);
        }

        $order = Order::where('buyer_id', $buyer_id)
                        ->where('user_id', $commerce_id)
                        ->where('status', 'confirmed')
                        ->first();
        // $order->articles = ArticleHelper::setArticlesKeyAndVariant($order->articles);
        return response()->json(['order' => $order], 200);
    }

    /**
     * Devuelve el último pedido del buyer autenticado para un comercio (usado en la
     * página de "gracias" del checkout y para armar el mensaje de WhatsApp).
     * Guard explícito: si no hay buyer autenticado (por ejemplo, checkout de invitado
     * que hace logout apenas creado el pedido), se responde 200 con order null en vez
     * de dejar que Eloquent resuelva where('buyer_id', null) como whereNull('buyer_id')
     * y devuelva el pedido de otro comprador.
     * Se devuelve 200 (no 401) a propósito: el SPA trata order === null como estado
     * válido y no debe disparar el interceptor de sesión expirada.
     * @param int $commerce_id ID del comercio (user_id) al que pertenece el pedido
     * @return \Illuminate\Http\JsonResponse ['order' => Order|null]
     */
    function current($commerce_id) {
        // ID del buyer autenticado (null si no hay sesión activa en el guard 'buyer')
        $buyer_id = $this->buyerId();

        // 'buyer.comercio_city_client' eager-loaded para que el fallback de teléfono
        // del mensaje de WhatsApp en Thanks.vue tenga el dato disponible
        $order = Order::where('user_id', $commerce_id)
                        ->orderBy('id', 'DESC')
                        ->with('articles', 'buyer.comercio_city_client', 'promociones_vinoteca', 'delivery_zone');

        // Mismo criterio que index(): el envío de Zipnova solo si la tabla existe.
        if (ZipnovaEsquemaHelper::tabla_envios()) {
            $order->with('envio');
        }

        // Y los combos, con el mismo criterio y por el mismo motivo (misión
        // combos-y-rangos-de-precio): acá el `withAll()` no participa, así que va a mano.
        if (ComboEsquemaHelper::disponible()) {
            $order->with(Combo::relaciones_para_la_tienda('combos.'));
        }

        if (!is_null($buyer_id)) {
            $order = $order->where('buyer_id', $buyer_id);
        } else {
            // Sin sesión de cuenta, el único pedido que esta sesión puede ver es el que ELLA
            // acaba de crear. Es el caso del comprador que hizo checkout con una cuenta que tiene
            // contraseña: BuyerController@store ya no lo loguea (era una toma de cuenta por
            // email), así que acá no hay buyer_id — pero la página de gracias tiene que andar
            // igual. Resolverlo por buyer_id sería reabrir la puerta que se acaba de cerrar.
            $pedidos = $this->pedidosDeLaSesion();

            if (empty($pedidos)) {
                return response()->json(['order' => null], 200);
            }

            $order = $order->whereIn('id', $pedidos);
        }

        return response()->json(['order' => $order->first()], 200);
    }

    /**
     * Crea el pedido.
     *
     * 🔴 Dos agujeros que tenia, y ninguno se arreglaba con auth:buyer solo:
     *
     *   1. `'buyer_id' => $request->buyer_id ? ... : ...` — el comprador al que se le atribuye el
     *      pedido venia DEL REQUEST. Cualquiera podia crear un pedido a nombre de otro.
     *      Ahora el buyer_id del request solo se respeta si quien pide es un VENDEDOR
     *      (buyers.seller_id no nulo), que es el unico caso legitimo: el vendedor de Golonorte
     *      cargando el pedido de un cliente (mixins/cart.js:268 lo manda siempre, por eso se
     *      IGNORA en vez de rechazar el request — asi el SPA viejo cacheado no se rompe).
     *   2. `Cart::find($request->cart_id)` sin comprobar de quien era el carrito: se podia
     *      convertir el carrito de otro en un pedido.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    function store(Request $request) {
        return ReservaStockWebHelper::con_carrito($request->cart_id, fn ($cart) => $this->guardar_pedido($request, $cart));
    }

    /**
     * Cobra con tarjeta ADENTRO de la tienda y, solo si Mercado Pago aprueba el pago, crea el pedido
     * (mision `tienda-cobro-tarjeta`, 24/11/2026): `POST /api/mercado-pago/tarjeta/pagar`.
     *
     * Es el mismo alta de pedido de `store()` —mismo candado de carrito y de configuracion, misma
     * transaccion, mismos controles (CAPTCHA, stock, envio, catalogo por lista) y mismos mails y aviso
     * una sola vez—, con un paso mas: justo antes de `Order::create`, con todos los controles ya
     * pasados, se cobra (`TarjetaMercadoPagoHelper::cobrar()`). Si el cobro no queda aprobado, se
     * devuelve el error al comprador y NO se crea pedido, ni lineas, ni reserva, ni mails, ni aviso.
     *
     * Si despues de un pago aprobado algo explota (la excepcion se lleva puesta la transaccion y el
     * pedido no existe), se pide la devolucion del pago y se responde 500 `pedido_no_creado`: nunca
     * queda plata cobrada sin pedido. Una excepcion ANTES del cobro (CAPTCHA, stock) sube igual que en `store()`.
     *
     * @param  \Illuminate\Http\Request  $request Lo mismo que `/orders` mas `payment_method_id`, `cuotas`, `monto_esperado` y `tarjeta` (token del Brick).
     * @return \Illuminate\Http\JsonResponse 201 `{order_id}`, o el error del cobro.
     */
    function pagar_con_tarjeta(Request $request) {
        // El cobro aprobado, si lo hubo (lo llena el closure de abajo); decide si hay que devolver el pago.
        $cobro_aprobado = null;

        $cobro = function (Cart $cart) use ($request, &$cobro_aprobado) {
            // Email de respaldo del pagador: el del comprador del pedido (el mismo que usa `/orders`).
            $comprador = Buyer::find($this->resolverBuyerIdDelPedido($request));
            $email_de_respaldo = $comprador && $comprador->email ? $comprador->email : $request->input('buyer.email');

            $resultado = TarjetaMercadoPagoHelper::cobrar($request, $cart, $email_de_respaldo);

            if ($resultado instanceof \Symfony\Component\HttpFoundation\Response) {
                return $resultado;
            }

            $cobro_aprobado = $resultado;

            TarjetaMercadoPagoHelper::anotar_en_el_carrito($cart, $resultado);

            // El cobro entero (pago aprobado y, si se reuso uno previo, los atributos reales del pedido).
            return $resultado;
        };

        try {
            return ReservaStockWebHelper::con_carrito($request->cart_id, fn ($cart) => $this->guardar_pedido($request, $cart, $cobro));
        } catch (\Throwable $e) {
            if (is_null($cobro_aprobado)) {
                throw $e;
            }

            $se_devolvio = TarjetaMercadoPagoHelper::devolver_pago($cobro_aprobado, $request->cart_id);

            // Si la devolucion fallo, el pago sigue aprobado: se anota en el carrito FUERA de la transaccion que se
            // revirtio, para que el proximo Pagar lo tome (`pago_ya_aprobado()`) sin depender de la busqueda.
            if (!$se_devolvio) {
                TarjetaMercadoPagoHelper::anotar_pago_sin_pedido($request->cart_id, $cobro_aprobado);
            }

            Log::error('OrderController@pagar_con_tarjeta: el pago se aprobo pero el pedido no se pudo crear', [
                'cart_id'    => $request->cart_id,
                'payment_id' => isset($cobro_aprobado['pago']['id']) ? $cobro_aprobado['pago']['id'] : null,
                'excepcion'  => get_class($e),
            ]);

            return response()->json([
                'codigo'  => 'pedido_no_creado',
                // Solo se dice que se devolvio si Mercado Pago acepto la devolucion. Si no, el pago sigue aprobado y el
                // proximo Pagar lo reusa (`TarjetaMercadoPagoHelper::cobrar()`): no se cobra de nuevo.
                'message' => $se_devolvio
                    ? 'No pudimos registrar tu pedido y devolvimos el pago. Probá de nuevo en unos minutos.'
                    : 'No pudimos registrar tu pedido. Volvé a tocar Pagar: no se te cobra de nuevo. Si no se resuelve, el comercio se va a contactar con vos.',
            ], 500);
        }
    }

    /**
     * Crea el pedido del carrito (el cuerpo de `store()`, compartido con `pagar_con_tarjeta()`).
     *
     * @param \Illuminate\Http\Request $request
     * @param \App\Cart|null $cart El carrito, ya con candado.
     * @param callable|null $cobro Solo en el cobro con tarjeta: se llama justo antes de crear el pedido y
     *        devuelve una respuesta (se devuelve tal cual, sin crear nada) o el pago aprobado (`array`).
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    private function guardar_pedido(Request $request, ?Cart $cart, ?callable $cobro = null) {
        // En esquemas viejos la guarda de stock puede no abrir una transacción.
        // Un pedido ajustado siempre necesita confirmar renglones y pivots de forma conjunta.
        if ($cart && DB::transactionLevel() === 0
            && (AjustesDeClienteHelper::hay_ajustes_anteriores($cart)
                || AjustesDeClienteHelper::tiene_ajustes(AjustesDeClienteHelper::del_comprador($cart->user_id)))) {
            return DB::transaction(fn () => $this->guardar_pedido($request, Cart::lockForUpdate()->find($cart->id), $cobro));
        }

        if (!$cart && $cobro) {
            return response()->json(['codigo' => 'carrito', 'message' => 'No encontramos tu carrito.'], 422);
        }

        /*
         * Pedido sobre un carrito que ya no existe (mision soporte-t179-m56): por ejemplo uno que otra
         * pestana reemplazo, o uno que se borro despues de enviarlo. Antes se respondia `200` vacio y
         * el SPA lo tomaba como pedido enviado (iba a "Gracias" sin pedido). Ahora es un 422 con
         * `codigo: carrito` y un mensaje claro, igual que el cobro con tarjeta de arriba.
         *
         * Solo si el request trae un `cart_id` real (entero positivo): un request sin carrito
         * (`cart_id` ausente o 0) sigue respondiendo 200 vacio, que es lo que fija
         * PedidoDevuelveOrderIdTest::test_el_reintento_de_mercado_pago_sigue_devolviendo_200_sin_cuerpo.
         */
        if (!$cart && is_numeric($request->cart_id) && (int) $request->cart_id > 0) {
            return response()->json([
                'codigo'  => 'carrito',
                'message' => 'No encontramos tu carrito. Revisalo y volvé a enviar el pedido.',
            ], 422);
        }

        if ($cart) {
            if (!CartOwnershipHelper::puede($cart)) {
                Log::warning('OrderController@store: se intento crear un pedido con un carrito ajeno', [
                    'cart_id' => $request->cart_id,
                ]);
                return response(null, 403);
            }

            // Doble clic o reintento del navegador: el carrito ya tiene su pedido pagado. No se cobra ni se
            // crea otro (crear otro borraria el anterior: `OrderHelper::deleteOrderCart()`).
            if ($cobro && ($ya_pagado = TarjetaMercadoPagoHelper::respuesta_si_ya_tiene_pedido_pagado($cart))) {
                return $ya_pagado;
            }

            if (ConsultaStockHelper::pedido_marcado($cart->order_id) || ReservaStockWebHelper::pedido_marcado($cart->order_id)) {
                return response()->json(['order_id' => $cart->order_id], 201);
            }

            // Antes de cualquier mutación: incluye fichas que /buyer dejó logueadas.
            \App\Http\Controllers\Helpers\CaptchaHelper::checkOrder($request);

            $buyer_id = $this->resolverBuyerIdDelPedido($request);

            // orders.buyer_id es NOT NULL: sin identidad el insert reventaba en 500. Se corta
            // antes y se dice que pasa.
            if (is_null($buyer_id)) {
                return response()->json(['error' => 'No hay comprador identificado para este pedido'], 401);
            }

            /*
             * 🔴 El comercio del pedido es el del CARRITO guardado (`carts.user_id`, el con el que se
             * creo), NUNCA el `commerce_id` del payload de este POST. Sirve para el `user_id` y para el
             * `num` del pedido, y es el mismo que usa la red de seguridad de abajo.
             *
             * Si el pedido naciera en el comercio del payload mientras la red evalua el del carrito, la
             * red se esquivaba en dos pasos (mision catalogo-por-lista-tienda, revision independiente
             * M2): guardar el carrito con el `commerce_id` de otro comercio sin listas —ahi nada se
             * descarta— y pedir el pedido con el comercio real. Cuando la restriccion sale de la
             * `position` (visitante, o logueado sin cliente del ERP), el pedido se creaba en el ERP real
             * con articulos que la lista no habilita.
             *
             * En el flujo del SPA el carrito y el payload son del mismo comercio, asi que esto no cambia
             * nada. Si no coinciden es un POST armado a mano y queda en el log.
             *
             * Y si el carrito no tuviera `user_id` (la columna `carts.user_id` es NOT NULL y ningun
             * camino real lo deja vacio, asi que es teorico) se cae al del payload, que es lo que hacia
             * este metodo antes: mejor eso que un pedido con `user_id` NULL, que revienta al insertar.
             */
            $commerce_id = $cart->user_id ?? $request->commerce_id;

            if (!is_null($request->commerce_id) && (int) $request->commerce_id !== (int) $commerce_id) {
                Log::warning('OrderController@store: el commerce_id del payload no es el del carrito, el pedido se crea en el del carrito', [
                    'cart_id'              => $cart->id,
                    'comercio_del_carrito' => $commerce_id,
                    'comercio_del_payload' => $request->commerce_id,
                ]);
            }

            /*
             * Catalogo por lista (mision catalogo-por-lista-tienda, 5/10/2026): un pedido no puede
             * llevar articulos que el comprador de la SESION no puede ver por su lista de precios.
             *
             * Es la red de seguridad, no el camino normal: el carrito ya descarta esas lineas al
             * guardarse (CartHelper::attachArticles). Lo que llega hasta aca es un carrito guardado
             * antes de que cambiara la lista, el de un visitante que despues se logueo como
             * mayorista sin volver a guardarlo, o un POST armado a mano.
             *
             * Va ANTES de cualquier escritura (el set_total() de los ajustes, la creacion del
             * pedido): un 422 aca deja el carrito exactamente como estaba, para que el comprador
             * saque esas lineas y vuelva a confirmar. Mismo estilo que los 422 con `codigo` del
             * envio de mas abajo (`opcion_envio`, `destino`), y es el contrato C3 con tienda-spa.
             * Un SPA viejo no conoce el codigo y cae en su aviso generico de "no pudimos guardar
             * tu pedido", que es lo correcto: el pedido no se creo.
             *
             * Sin lista restringida no lee ni las lineas del carrito: cero queries de mas.
             */
            $no_disponibles = CatalogoPorListaHelper::no_visibles_del_carrito($cart);

            if (count($no_disponibles) > 0) {
                Log::warning('OrderController@store: el carrito tiene articulos que el comprador no puede ver por su lista de precios', [
                    'cart_id'   => $cart->id,
                    'articulos' => array_column($no_disponibles, 'id'),
                ]);

                return response()->json([
                    'codigo'    => 'articulos_no_disponibles',
                    'message'   => 'Algunos artículos de tu carrito ya no están disponibles: '
                        .implode(', ', array_column($no_disponibles, 'name'))
                        .'. Sacalos del carrito para confirmar el pedido.',
                    'articulos' => $no_disponibles,
                ], 422);
            }

            /*
             * Los descuentos y recargos del cliente con los que se pricea este carrito (mision
             * descuentos-recargos-por-cliente). Son los del comprador de la SESION —el que priceo
             * las lineas, igual que la oferta personalizada—, no los del `buyer_id` que un vendedor
             * puede mandar a nombre de otro.
             *
             * 🔴 La invariante: los pivots del pedido son EXACTAMENTE los ajustes con los que se
             * pricearon sus renglones. El SPA ya guarda el carrito (PUT /api/carts, que vuelve a
             * pricear todas las lineas con los ajustes del momento) justo antes de este POST
             * (`mixins/cart.js::makeOrder`), asi que en el camino normal esto no cambia nada. El
             * `set_total()` de aca cubre lo que queda en el medio: que el comerciante cambie los
             * ajustes entre ese PUT y este POST, o un POST que llegue sin el PUT previo. Con esto
             * las lineas quedan con los ajustes de hoy, y son esos los que se guardan abajo.
             *
             * No hay excepcion por `payment_id`: con Mercado Pago el pedido se crea ANTES de pagar
             * (el mismo makeOrder), y el PUT previo ya re-pricea igual, asi que una guarda por el
             * pago no protegeria ningun monto cobrado.
             */
            $configuracion = ConsultaStockHelper::configuracion($cart);
            $consultas_activas = ConsultaStockHelper::activa($configuracion);
            // Faltantes viejos de renglones sin tope: se saneaban solo al abrir el carrito (ronda 2, R2-1).
            // R3-1: si el saneo cambio cantidades, `carts.total` se recalcula antes de crear el pedido
            // (`orders.total` se copia de ahi). Sin cambios no hay consultas de mas.
            if (CartStockNoticeHelper::sanear_faltantes_sin_tope($cart)) {
                CartHelper::set_total($cart);
            }
            // Un carrito con solo renglones esperando stock no tiene nada para enviar.
            CartStockNoticeHelper::validar_hay_unidades_para_enviar($cart);
            ReservaStockWebHelper::validar_cantidades_carrito($cart, $configuracion);
            $consultas = $this->consultas_del_pedido($request, $cart, $configuracion, $consultas_activas);
            $a_consultar = !empty($consultas);

            // Un pedido a consultar no se cobra online: con tarjeta, primero el negocio revisa la disponibilidad.
            if ($cobro && $a_consultar) {
                ConsultaStockHelper::fallar('El negocio tiene que revisar la disponibilidad antes de cobrar este pedido.');
            }

            // 🔴 Ningun pedido de tarjeta nace sin cobro: por el camino de siempre (`POST /orders`, por ejemplo
            // una SPA vieja contra esta API) un carrito con el metodo de tarjeta se frena ANTES de crear nada.
            if (!$cobro && !$a_consultar && $cart->payment_method_id
                && TarjetaMercadoPagoHelper::es_tarjeta($cart->payment_method)) {
                return response()->json([
                    'codigo'  => 'pagar_con_tarjeta',
                    'message' => 'Para pagar con tarjeta completá los datos de la tarjeta.',
                ], 422);
            }

            $ajustes_de_cliente = AjustesDeClienteHelper::del_comprador($cart->user_id);

            if (AjustesDeClienteHelper::tiene_ajustes($ajustes_de_cliente) || AjustesDeClienteHelper::hay_ajustes_anteriores($cart)) {
                CartHelper::set_total($cart);
            }
            $recargo_web_ajustado = AjustesDeClienteHelper::recargo_web($cart, $ajustes_de_cliente);
            $subtotal = $recargo_web_ajustado === null
                ? $cart->total
                : CartHelper::subtotal_web_ajustado($cart, $recargo_web_ajustado);
            $cambio_de_subtotal = CartHelper::respuesta_si_cambio_subtotal_ajustado(
                $cart, $request->input('subtotal_ajustado_esperado'), $subtotal
            );
            if ($cambio_de_subtotal) {
                return $cambio_de_subtotal;
            }

            /*
             * 🔴 Un pedido nunca nace con Zipnova si el comercio ya no lo ofrece (misión
             * formas-envio-direcciones-maps, 19/10/2026): destildó "Ofrecer envío por correo con
             * Zipnova" o el conector dejó de estar conectado DESPUÉS de que el comprador eligió la
             * opción. El carrito no lo ve solo: con la cotización vigente (menos de 24 h, mismas
             * líneas y mismo CP) no vuelve a cotizar. Y si el pedido naciera igual, al confirmarlo
             * en el ERP se generaría —y se le cobraría al comercio— un envío que apagó.
             *
             * La pregunta es la misma que publica `GET /api/commerce/{id}` (`envios_zipnova`):
             * esquema + llave del comercio + conector, y nunca lanza. Va ANTES de crear nada; el
             * comprador vuelve a elegir la forma de envío, con el mismo `codigo` que el SPA ya
             * maneja para "volvé a elegir".
             */
            $opcion_de_envio = EnvioCartHelper::opcion_de($cart);

            if (!is_null($opcion_de_envio)) {
                // Misión envios-andreani (25/11/2026): la pregunta es por el proveedor de ESA opción. Un pedido de
                // Andreani directo sólo necesita que Andreani siga ofrecido, aunque el comercio no tenga Zipnova.
                $es_andreani = CotizadorDeEnviosService::proveedor_de($opcion_de_envio) === 'andreani';

                $ofrecido = $es_andreani
                    ? AndreaniCotizadorService::disponibilidad_publica($commerce_id)['envios_andreani']
                    : !empty(ZipnovaCotizadorService::disponibilidad_publica($commerce_id)['envios_zipnova']);

                if (!$ofrecido) {
                    Log::warning('OrderController@store: el carrito trae una opción de ' . ($es_andreani ? 'Andreani' : 'Zipnova') . ' y el comercio ya no la ofrece, se pide volver a elegir', [
                        'cart_id'     => $cart->id,
                        'commerce_id' => $commerce_id,
                    ]);

                    return response()->json([
                        'codigo'  => 'opcion_envio',
                        'message' => 'Esa forma de envío ya no está disponible. Elegí otra.',
                    ], 422);
                }
            }

            // Envío por correo (misión zipnova-envios): el precio guardado tiene que ser el de
            // las líneas REALES del carrito y no haber vencido. Si un camino cambió las líneas
            // sin re-cotizar (o pasaron las 24 horas), se corta ANTES de crear el pedido y sin
            // re-cotizar acá: en el flujo de Mercado Pago la preferencia ya viajó con el precio,
            // así que lo único honesto es que el comprador vuelva a elegir la forma de envío.
            $motivo = EnvioCartHelper::motivo_para_recotizar($cart);

            if (!is_null($motivo)) {
                Log::warning('OrderController@store: el envío del carrito no corresponde a sus líneas, se pide volver a elegir', [
                    'cart_id' => $cart->id,
                    'motivo'  => $motivo,
                ]);

                return response()->json([
                    'codigo'  => 'opcion_envio',
                    'message' => $motivo === 'vencida'
                        ? 'La cotización del envío venció: volvé a elegir la forma de envío'
                        : 'Cambió el carrito: volvé a elegir la forma de envío',
                ], 422);
            }

            // Y un pedido con opción de Zipnova y sin la dirección completa no se puede despachar
            // desde el ERP, así que también se corta acá. El SPA valida lo mismo antes de llegar;
            // esto es la última guarda.
            $faltantes_del_destino = EnvioCartHelper::faltantes_del_destino($cart);

            if (count($faltantes_del_destino) > 0) {
                return response()->json([
                    'codigo'  => 'destino',
                    'message' => 'Faltan datos de la dirección de entrega para generar el envío.',
                    'errors'  => array_fill_keys($faltantes_del_destino, ['Este dato es obligatorio para el envío.']),
                ], 422);
            }

            // La dirección de entrega elegida en el checkout (misión formas-envio-direcciones-maps):
            // la foto del carrito, o [] si no hay (esquema viejo, retiro, SPA viejo).
            $atributos_de_direccion = $this->atributos_de_direccion($cart);

            // Si el carrito va por Zipnova, la dirección del pedido es el destino del envío en
            // texto (el ERP viejo y los mails la muestran tal cual). Si no va por Zipnova pero el
            // comprador eligió una dirección de entrega, es esa en una línea, armada por el
            // servidor y no la que manda el body. Si no, lo que resolvió get_address() como siempre.
            $address = EnvioCartHelper::direccion_en_texto($cart);
            if (is_null($address) && isset($atributos_de_direccion['envio_direccion'])) {
                $address = BuyerAddress::linea_en_texto($atributos_de_direccion['envio_direccion']);
            }
            if (is_null($address)) {
                $address = $this->get_address($request);
            }

            // El cobro con tarjeta (solo en `pagar_con_tarjeta`): con todos los controles pasados y antes de
            // crear nada. Una respuesta corta el alta; el pago aprobado queda anotado en el carrito (que
            // `Order::create` lee) y sus datos de cobro viajan al pedido.
            $pago_cobrado = null;
            $atributos_del_pago_previo = [];
            $es_pago_previo = false;

            if ($cobro) {
                $resultado_del_cobro = $cobro($cart);

                if ($resultado_del_cobro instanceof \Symfony\Component\HttpFoundation\Response) {
                    return $resultado_del_cobro;
                }

                $pago_cobrado              = is_array($resultado_del_cobro) && isset($resultado_del_cobro['pago']) ? $resultado_del_cobro['pago'] : null;
                $atributos_del_pago_previo = is_array($resultado_del_cobro) && isset($resultado_del_cobro['atributos_de_pedido']) ? $resultado_del_cobro['atributos_de_pedido'] : [];
                $es_pago_previo            = is_array($resultado_del_cobro) && !empty($resultado_del_cobro['previo']);
            }

            Log::info('Fecha entrega carrito: '.$cart->fecha_entrega);
        	$order = Order::create(array_merge([
                'num'                       => $this->num('orders', $commerce_id),
                'buyer_id'                  => $buyer_id,
                'seller_id'                 => $request->seller_id ? $request->seller_id : null,
        		// 'buyer_id'                  => $buyer_id,
        		'user_id'                   => $commerce_id,
                // 'status'                    => 'unconfirmed',
                'payment_id'                => $a_consultar ? null : $cart->payment_id,
                'payment_card_info_id'      => $a_consultar ? null : $cart->payment_card_info_id,
                'payment_method_id'         => $a_consultar ? null : $cart->payment_method_id,
                'delivery_zone_id'          => $cart->delivery_zone_id,
                'cupon_id'                  => $cart->cupon_id,
        		'percentage_card'           => null,
        		'deliver'                   => $cart->deliver,
                'description'               => $cart->description,
                'order_status_id'           => $this->getModelBy('order_statuses', 'name', 'Sin confirmar', false, 'id'),
                'payment_method_discount'   => $a_consultar ? null : OrderHelper::getPaymentMethodDiscount($cart),
                'payment_method_surchage'   => $a_consultar ? null : OrderHelper::getPaymentMethodSurchage($cart),
                'address_id'                => ReservaStockWebHelper::activa($configuracion) ? ReservaStockWebHelper::deposito_principal($commerce_id) : 0,
                'total'                     => $subtotal,
                'fecha_entrega'             => $cart->fecha_entrega,
                'address'                   => $address,
        	// Las columnas envio_* copiadas del carrito, solo si el esquema está y el carrito va
        	// por Zipnova (vacío en cualquier otro caso: el create de siempre no cambia).
        	], EnvioCartHelper::atributos_para_pedido($cart),
        	// La foto de lo que se cobro de envio por una forma propia (precio y motivo del "gratis").
        	EnvioZonaPropiaHelper::atributos_para_pedido($cart),
        	// Las cuotas de Mercado Pago (mision tienda-cuotas-mercado-pago): `cuotas` y el recargo neto
        	// resuelto de la base, solo con el esquema y si el carrito eligio cuotas (vacio si no).
            $a_consultar ? [] : CuotasMercadoPagoHelper::atributos_para_pedido($cart),
        	// Lo que Mercado Pago cobro de verdad (cuotas y medio), solo en el cobro con tarjeta.
        	$pago_cobrado ? CuotasMercadoPagoHelper::atributos_de_cobro($pago_cobrado) : [],
        	// Si se reuso un pago aprobado previo: las cuotas y el recargo REALES que Mercado Pago cobro (pisan los de la opcion elegida).
        	$atributos_del_pago_previo,
        	// La direccion de entrega (`buyer_address_id` + `envio_direccion`), solo con el esquema y si
        	// el carrito tiene una (vacio si no: el create de siempre no cambia).
        	$atributos_de_direccion));

            // Datos del navegador del comprador (IP, user agent y el campo opcional `meta` de la SPA) para el
            // Purchase de la API de conversiones de Meta (mision meta-campanas-agente, E2). El webhook de Mercado
            // Pago lo manda mas tarde desde los servidores de MP y necesita el user agent de ACA. Sin la columna
            // (empresa sin actualizar) no hace nada, y nunca tira.
            MetaConversionesTiendaService::guardar_datos_del_navegador($order->id, $request);

            Log::info('order address:');
            Log::info($order->address);


            $cart = CartHelper::getFullModel($cart->id);

            Log::info('Se van a agregar estos articulos al pedido N° '.$order->num);
            foreach ($cart->articles as $article) {
                Log::info($article->name.'. Cantidad: '.$article->pivot->amount.'. Notas: '.$article->pivot->notes);
            }
            
            OrderHelper::attachArticles($cart, $order, $request->dolar_blue, $consultas, $recargo_web_ajustado);
            OrderHelper::attachPromocionesVinoteca($cart, $order, $request->dolar_blue, $recargo_web_ajustado);
            // Los combos del carrito viajan al pedido igual que las promos (mision
            // combos-y-rangos-de-precio). Si esta base no tiene `order_combo` el helper no hace
            // nada y el pedido se crea como siempre.
            OrderHelper::attachCombos($cart, $order, $recargo_web_ajustado);

            ReservaStockWebHelper::reservar_pedido($order);

            // Los ajustes del cliente con su porcentaje de hoy (la foto), para que el ERP los
            // muestre en el pedido y se los pase a la venta al confirmarlo. Sin ajustes o sin las
            // tablas del pedido no escribe nada: el pedido queda exactamente como hoy.
            AjustesDeClienteHelper::guardar_en_el_pedido($order->id, $ajustes_de_cliente);

            OrderHelper::updateCurrentCart($cart, $order);
            OrderHelper::deleteOrderCart($cart);

            $order = Order::where('id', $order->id)
                            ->withAll()
                            ->first();
            $order->articles = ArticleHelper::setArticlesVariants($order->articles);
            
            // MessageHelper::sendOrderCreatedMessage($order);

            // Mails del pedido (aviso al comercio + confirmacion al comprador). Se despachan
            // DESPUES de la respuesta HTTP: el comprador ve su confirmacion al instante y no espera
            // los round-trips de SMTP. Que se envien o no, y a que casillas, lo decide la
            // Configuracion Online del comercio (ya no hay ninguna variable de entorno de por medio).
            //
            // El try/catch es deliberadamente redundante con el que ya tiene SendOrderEmails::handle():
            // el pedido YA esta creado en la base a esta altura, y bajo ninguna circunstancia un
            // problema con el correo puede devolver un error al comprador y dejarlo sin saber si su
            // compra entro (bug real: rompia el checkout en tienda-spa).
            try {
                // afterResponse solo no alcanza: la reserva puede tener una transacción externa.
                // Registrar el callback recién al commit evita mails de pedidos revertidos.
                $dispatchMail = static function () use ($order) {
                    try {
                        SendOrderEmails::dispatchAfterResponse($order->id);
                    } catch (\Throwable $ignored) {
                        // El pedido ya confirmado no depende del subsistema de correo.
                    }
                };
                if (\Illuminate\Support\Facades\DB::transactionLevel() > 0) {
                    \Illuminate\Support\Facades\DB::afterCommit($dispatchMail);
                } else {
                    $dispatchMail();
                }
            } catch (\Throwable $ignored) {
                // Error auxiliar: no modificar el resultado del pedido persistido.
            }

            // Aviso por broadcast al sistema del comercio (empresa-spa) de que entro un pedido
            // nuevo. Es el reemplazo de la linea comentada mas arriba
            // (MessageHelper::sendOrderCreatedMessage): aquella ademas le mandaba un correo al
            // comprador y escribia en `messages`, y por eso rompia el guardado del pedido. Esta
            // emite SOLO por broadcast (ver App\Notifications\OrderCreated).
            //
            // 🔴 Va ULTIMO, despues del despacho de los mails, y el orden NO es indistinto:
            // los dos son callbacks de Application::terminate(), que los corre en un while sin
            // try/catch, o sea que si uno tira los siguientes NO corren. Ademas, con
            // QUEUE_CONNECTION=sync el envio a Pusher es sincronico y su cliente Guzzle tiene
            // timeout de 30 segundos: si el aviso fuera primero, un Pusher caido le meteria esa
            // espera al mail de confirmacion del comprador, o se lo llevaria puesto si el proceso
            // muere antes. El aviso es para la pantalla del comercio; el mail es del comprador, y
            // el comprador va primero.
            //
            // El try/catch de aca cubre solo el REGISTRO del callback (dispatchAfterResponse no
            // ejecuta nada: solo apila un closure en terminating()). La proteccion real vive en el
            // catch de BroadcastOrderCreated::handle(), que es donde corre el aviso. Se deja igual
            // porque el pedido YA esta creado a esta altura y nada del aviso puede devolverle un
            // error al comprador.
            try {
                BroadcastOrderCreated::dispatchAfterResponse($order->id, $order->num, $order->user_id);
            } catch (\Throwable $e) {
                Log::error('OrderController@store: fallo el despacho del aviso por broadcast, el pedido igual se creo bien', [
                    'order_id' => $order->id,
                    'error'    => $e->getMessage(),
                ]);
            }

            // Aviso al asistente personal del duenio (WhatsApp) de que entro un pedido: el job le
            // avisa a empresa-api, que empuja al admin (mision whatsapp-aviso-pedido).
            //
            // 🔴 Va ULTIMO, despues del mail del comprador y del broadcast, y el orden NO es
            // indistinto: son callbacks de Application::terminate() (while sin try/catch), asi que
            // uno lento o que tire demora o se lleva puestos a los siguientes. Este es un POST HTTP a
            // otro servidor (hasta 2 s de conexion + 4 s totales): el comprador va primero, despues
            // la pantalla del comercio, y recien al final este aviso.
            //
            // Mismo patron afterCommit que el mail: empresa tiene que poder leer el pedido ya
            // commiteado. El try/catch cubre solo el REGISTRO del callback; el job no tira nunca.
            try {
                $dispatchAvisoAlAsistente = static function () use ($order) {
                    try {
                        AvisarPedidoAlAsistente::dispatchAfterResponse($order->id);
                    } catch (\Throwable $ignored) {
                        // El pedido ya confirmado no depende del aviso al asistente.
                    }
                };
                if (\Illuminate\Support\Facades\DB::transactionLevel() > 0) {
                    \Illuminate\Support\Facades\DB::afterCommit($dispatchAvisoAlAsistente);
                } else {
                    $dispatchAvisoAlAsistente();
                }
            } catch (\Throwable $ignored) {
                // Error auxiliar: no modificar el resultado del pedido persistido.
            }

            // Purchase del servidor hacia la API de conversiones de Meta (mision meta-campanas-agente, E2).
            //
            // Va DESPUES de los mails, el broadcast y el aviso al asistente (el comprador, la pantalla del comercio y
            // el asistente van primero) y con el mismo patron afterCommit: el job lee el pedido ya commiteado. Sale
            // con event_id `cc-pedido-<id>`, el mismo que el fbq de la pagina de gracias, y el candado
            // `orders.meta_purchase_enviado_at` garantiza un solo Purchase por pedido.
            //
            // Un pedido de Checkout Pro (tipo MercadoPago) se crea ANTES de pagar: no hay compra todavia. Ese lo manda
            // el webhook cuando el pago pasa a `approved`. El cobro con tarjeta (`$cobro`) ya viene aprobado.
            // Sin pixel, token o `meta_eventos_activos` no se encola nada; nunca tira ni cambia la respuesta.
            try {
                $metodo_del_pedido = $order->payment_method_id ? PaymentMethod::with('type')->find($order->payment_method_id) : null;

                if ($cobro || !CuotasMercadoPagoHelper::es_mercado_pago($metodo_del_pedido)) {
                    MetaConversionesTiendaService::programar_purchase_al_commit($order->id, $order->user_id);
                }
            } catch (\Throwable $ignored) {
                // Error auxiliar: no modificar el resultado del pedido persistido.
            }

            Log::info('Termino');

            // Se registra el pedido como propio de esta sesion. Lo necesita la pagina de gracias
            // cuando la compra se hizo con identidad de checkout y no con sesion de cuenta: ver
            // current() mas arriba y Controller@checkoutBuyerId.
            $pedidos = $this->pedidosDeLaSesion();
            $pedidos[] = (int) $order->id;
            session()->put(self::CLAVE_PEDIDOS, array_values(array_slice(array_unique($pedidos), -10)));

            // Devuelve el id del pedido recien creado. Antes esto era un `response(null, 201)`
            // con el cuerpo VACIO, y eso dejaba ciego al evento `checkout_complete` del tracking
            // (mision tracking-buyers-tienda) justo en el medio de pago dominante: en la rama de
            // Mercado Pago el SPA (mixins/cart.js) nunca llama a getCurrentOrder, asi que no tenia
            // de donde sacar el id y el evento se iba sin order_id. Sin order_id no hay como atar
            // la venta al recorrido del comprador, que es lo unico que cierra el embudo.
            //
            // El cambio es ESTRICTAMENTE ADITIVO y por eso es admisible tocar este controller:
            // pasar de cuerpo vacio a cuerpo con una clave no rompe al SPA viejo (ignora el
            // cuerpo del 201) ni al SPA nuevo contra una API vieja (lee el id de forma
            // defensiva). El status sigue siendo 201 y no se saca ni se renombra nada.
        	// `pago_previo` (aditivo, solo si se reuso un pago aprobado anterior) para que la SPA lo muestre.
        	// Con pago previo suma tambien `order: {cuotas_cobradas, total_cobrado}`: lo que Mercado Pago cobro de verdad.
        	$respuesta_del_pedido = ['order_id' => $order->id];

        	if ($es_pago_previo && $pago_cobrado) {
        	    $respuesta_del_pedido['pago_previo'] = true;
        	    $respuesta_del_pedido['order'] = [
        	        'cuotas_cobradas' => isset($pago_cobrado['installments']) && (int) $pago_cobrado['installments'] >= 1 ? (int) $pago_cobrado['installments'] : 1,
        	        'total_cobrado'   => isset($pago_cobrado['transaction_amount']) ? round((float) $pago_cobrado['transaction_amount'], 2) : null,
        	    ];
        	}

        	return response()->json($respuesta_del_pedido, 201);
        }
        return response(null, 200);
    }

    /**
     * Decide a que comprador se le atribuye el pedido.
     *
     * El `buyer_id` del request SOLO se respeta si quien pide es un vendedor. Es el unico caso
     * legitimo en el que alguien carga un pedido a nombre de otro: el vendedor de Golonorte
     * eligiendo un cliente en components/payment/components/SellerSelectClient.vue.
     *
     * Para todos los demas se usa la identidad de la sesion: el comprador logueado, o la identidad
     * de checkout que dejo BuyerController@store para el invitado.
     *
     * ⚠️ Se IGNORA el buyer_id ajeno en vez de rechazar el request a proposito. mixins/cart.js:268
     * lo manda SIEMPRE (viene del store del carrito, que es null salvo en el flujo de vendedor),
     * asi que rechazar rompería al SPA viejo cacheado en cuanto ese valor viniera con algo.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return int|null
     */
    function resolverBuyerIdDelPedido($request) {
        $propio = $this->checkoutBuyerId();

        if ($request->buyer_id) {
            $vendedor = $this->buyer();

            if (!is_null($vendedor) && !is_null($vendedor->seller_id)) {
                /*
                 * 🔴 Ser vendedor NO alcanza: hay que comprobar que el comprador sea de SU
                 * comercio. Sin esto, un vendedor del comercio A carga un pedido a nombre de un
                 * cliente del comercio B, y como la tienda comparte base con el ERP, ese pedido
                 * confirmado termina en una venta contra la cuenta corriente de esa persona.
                 *
                 * Es el mismo criterio que BuyerController@search: el comercio sale del vendedor,
                 * nunca del request. Ese se aplico bien y este se habia olvidado — lo encontro la
                 * revision independiente del diff.
                 */
                $comprador = Buyer::find($request->buyer_id);

                if (!is_null($comprador) && (int) $comprador->user_id === (int) $vendedor->user_id) {
                    return (int) $comprador->id;
                }

                Log::warning('OrderController@store: un vendedor intento cargar un pedido a nombre de un comprador de otro comercio', [
                    'buyer_id_pedido'  => $request->buyer_id,
                    'comercio_pedido'  => is_null($comprador) ? null : $comprador->user_id,
                    'comercio_vendedor'=> $vendedor->user_id,
                ]);

                return $propio;
            }

            Log::warning('OrderController@store: se ignoro un buyer_id del request de alguien que no es vendedor', [
                'buyer_id_pedido' => $request->buyer_id,
                'buyer_id_real'   => $propio,
            ]);
        }

        return $propio;
    }

    /**
     * Resuelve la dirección que se guarda en el pedido.
     *
     * Prioridad 1: el campo `address` de primer nivel del request. Es la dirección que el
     * comprador VIO en el formulario del checkout y aceptó al confirmar. Gana siempre, incluso
     * si el Buyer o el Client del ERP tienen otra guardada: si el comprador escribió "Sarmiento
     * 123", el pedido va a "Sarmiento 123" y no a donde vivía hace dos años.
     *
     * El resto son fallbacks defensivos para requests que no traigan ese campo (SPA viejo
     * cacheado, reintentos de Mercado Pago). No se eliminan, pero en el flujo normal no se usan.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string|null
     */
    function get_address($request) {
        // Prioridad 1: el campo address de primer nivel del request
        // (la dirección que el comprador vio y escribió en el formulario del checkout)
        if (isset($request['address']) && trim($request['address']) !== '') {
            return trim($request['address']);
        }

        // Fallbacks defensivos para requests antiguos o reintentos que no traigan address
        if (isset($request['selected_buyer']['comercio_city_client']['address'])) {
            return $request['selected_buyer']['comercio_city_client']['address'];
        }
        if (!empty($request['buyer']['address'])) {
            return $request['buyer']['address'];
        }
        if (isset($request['buyer']['comercio_city_client']['address'])) {
            Log::info('retun address del comercio_city_client:');
            Log::info($request['buyer']['comercio_city_client']['address']);
            return $request['buyer']['comercio_city_client']['address'];
        }
        return null;
    }


    /**
     * Las columnas de la dirección de entrega que `store()` copia del carrito al pedido (misión
     * formas-envio-direcciones-maps, 19/10/2026): `buyer_address_id` y la foto `envio_direccion`.
     *
     * Vacío —y entonces el `Order::create` de siempre no cambia— si la base no tiene el esquema
     * (`DireccionesEsquemaHelper`), si el pedido no se envía o si el carrito no tiene dirección
     * elegida (un SPA viejo nunca la manda). Se copia sea cual sea la forma de envío: Zipnova, una
     * forma propia o ninguna; para Zipnova, `envio_destino` sigue siendo la fuente del envío.
     *
     * @param \App\Cart $cart
     * @return array
     */
    private function atributos_de_direccion($cart) {
        if (!DireccionesEsquemaHelper::disponible() || (int) $cart->deliver !== 1) {
            return [];
        }

        if (!is_array($cart->envio_direccion) || count($cart->envio_direccion) === 0) {
            return [];
        }

        return [
            'buyer_address_id' => is_numeric($cart->buyer_address_id) ? (int) $cart->buyer_address_id : null,
            'envio_direccion'  => $cart->envio_direccion,
        ];
    }

    private function consultas_del_pedido(Request $request, Cart $cart, $configuracion, $activa)
    {
        $acepta = $request->boolean('aceptar_consulta_stock');
        $marcado = ConsultaStockHelper::carrito_marcado($cart);
        if (!$activa && !$marcado && !$acepta) {
            return [];
        }

        // Los renglones esperando stock no se controlan: no viajan al pedido.
        $lineas = ConsultaStockHelper::lineas_del_carrito($cart)
            ->reject(fn ($linea) => CartStockNoticeHelper::es_linea_esperando_stock($linea))->values();
        $consultas = ConsultaStockHelper::clasificar($cart, $lineas, $configuracion, $activa);
        if ($acepta !== !empty($consultas)) {
            ConsultaStockHelper::fallar('Cambió la disponibilidad de tu pedido. Revisá el carrito antes de enviarlo.');
        }

        foreach ($lineas as $linea) {
            $clave = ConsultaStockHelper::clave_linea($linea->article_id, $linea->variant_id);
            if (isset($consultas[$clave]) !== (bool) ($linea->stock_a_consultar ?? false)) {
                ConsultaStockHelper::fallar('Cambió la disponibilidad de tu pedido. Volvé a guardar el carrito.');
            }
            if (isset($consultas[$clave]) && (float) $linea->price <= 0) {
                ConsultaStockHelper::fallar('Un artículo a consultar ya no tiene un precio disponible.');
            }
        }

        if ($consultas && ($cart->preferencia_online_emitida || $cart->payment_id || $cart->order_id)) {
            ConsultaStockHelper::fallar(
                'El carrito tiene un pago iniciado. Volvé a guardar el carrito para enviar el pedido a consultar.',
                'consulta_stock_carrito_con_pago'
            );
        }

        return $consultas;
    }
}
