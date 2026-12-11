<?php

namespace App\Http\Controllers\Helpers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MercadoPago\Customer;
use MercadoPago\SDK;

class OnlinePaymentHelper {

    function __construct($commerce, $payment_method, private ?float $recargo_web_ajustado = null) {
        $this->commerce = $commerce;
        $this->payment_method = $payment_method;
    }

    /**
     * Arma los items que se le cobran al comprador en la pasarela: los articulos con el recargo
     * del comercio y del medio de pago, el cupon aplicado, y el envio.
     *
     * El envio puede venir de dos lados, nunca de los dos a la vez:
     *   - `$delivery_zone`: la zona propia del comercio, tal como la manda el SPA (flujo viejo).
     *   - `$envio_precio`: el envio por correo (Zipnova, mision zipnova-envios), leido por el
     *     controller de `carts.envio_precio` — del carrito, NUNCA del body — y agregado solo si es
     *     mayor a cero (0 = el comercio absorbio el envio). El parametro es opcional para que los
     *     otros llamadores (PaywayController) sigan igual.
     *
     * Una zona "a convenir" (`costo_a_convenir`, mision formas-envio-direcciones-maps) no agrega
     * ningun item: el costo lo coordinan el comercio y el comprador, nada se cobra online. Tampoco
     * un item de $0: un renglon "Envio $0" se lee como envio gratis, y no se pudo verificar (sin
     * red en los tests) que Mercado Pago acepte un `unit_price` 0, asi que no se le manda. Cubre la
     * zona que manda el SPA en el body (Payway, preferencia sin carrito); con carrito,
     * `MercadoPagoController::articulos_a_cobrar()` ya no la pasa.
     *
     * @param array|null $cupon
     * @param array|null $delivery_zone
     * @param array $articles
     * @param float|null $envio_precio
     * @return array
     */
    function setPrices($cupon, $delivery_zone, $articles, $envio_precio = null) {
        $index = 0;
        if (!is_null($cupon)) {
            if (!is_null($cupon['amount'])) {
                $total_amount = $cupon['amount'];
                foreach ($articles as $article) {
                    $price = $this->getArticlePrice($article) * $article['amount'];
                    if ($price > $total_amount) {
                        Log::info('Descontando '.$total_amount.' a '.$article['name'].' price: '.$price);
                        $price -= $total_amount;
                        $total_amount = 0;
                        $price = $price / $article['amount'];
                        $new_article = [
                            'name'      => $article['name'],
                            'amount'    => $article['amount'],
                            'final_price'     => $price,
                        ];
                        $articles[$index] = $new_article;
                    } else {
                        $price -= 1;
                        $total_amount -= $price;
                        Log::info('No alcanzo. Descontando '.$price.' a total_amount: '.$total_amount);
                        $total_amount -= $price;
                        Log::info('total_amount: '.$total_amount);
                        $price = 1 / $article['amount'];
                        $new_article = [
                            'name'      => $article['name'],
                            'amount'    => $article['amount'],
                            'final_price'     => $price,
                        ];
                        $articles[$index] = $new_article;
                    }
                    $index++;
                }
            } else if (!is_null($cupon['percentage'])) {
                foreach ($articles as $article) {
                    $price = $this->getArticlePrice($article);
                    Log::info($article['name'].' $'.$price.' x '.$article['amount']);
                    $new_article = [
                        'name'      => $article['name'],
                        'amount'    => $article['amount'],
                    ];
                    Log::info('Descontando '.$cupon['percentage'].'% a '.$price);
                    $new_article['final_price'] = $price - floatval($price) * floatval($cupon['percentage']) / 100;
                    $articles[$index] = $new_article;
                    Log::info('Quedo en $'.$articles[$index]['final_price']);
                    $index++;
                }
            }
        } else {
            foreach ($articles as $article) {
                $new_article = [
                    'name'          => $article['name'],
                    'final_price'   => $this->getArticlePrice($article),
                    'amount'        => $article['amount'],
                ];
                $articles[$index] = $new_article;
                $index++;
            }
        }
        if (!is_null($delivery_zone) && !DireccionesEsquemaHelper::zona_a_convenir($delivery_zone)) {
            $articles[] = [
                'name'          => 'Envio',
                'amount'        => 1,
                'final_price'   => $delivery_zone['price'],
            ];
        }
        if (!is_null($envio_precio) && is_numeric($envio_precio) && (float) $envio_precio > 0) {
            $articles[] = [
                'name'          => 'Envio',
                'amount'        => 1,
                'final_price'   => round((float) $envio_precio, 2),
            ];
        }
        return $articles;
    }

    /**
     * Los items que se le cobran al comprador de un carrito resuelto (articulos, promociones de
     * vinoteca, combos, cupon y envio), SIEMPRE leidos del carrito y de la base, nunca de un body.
     *
     * Es la rama «con carrito» de `MercadoPagoController::articulos_a_cobrar()` movida aca (mision
     * `tienda-cobro-tarjeta`, 24/11/2026) para que el Checkout Pro y el cobro con tarjeta adentro de
     * la tienda compartan UNA sola lista de lo que se cobra: la leccion de la «cuarta coleccion» (si
     * un carrito gana algo comprable y un camino no lo suma, se cobra de menos en silencio). El
     * controller delega en este metodo, asi que los tests que lo invocan por reflexion siguen
     * midiendo lo mismo. Ver el docblock de `articulos_a_cobrar()` para el porque de cada punto
     * (withTrashed, promociones, combos detras de su guarda de esquema, envio de Zipnova o zona; la zona
     * propia puede ser gratis por monto o por combo: ver `EnvioZonaPropiaHelper`).
     *
     * @param \App\Cart $cart Carrito ya resuelto (y de la sesion: eso lo verifica quien llama).
     * @param \App\User $commerce Comercio que cobra (con su `online_configuration`).
     * @param \App\PaymentMethod $payment_method Metodo de pago elegido (su recargo y descuento se aplican por linea).
     * @return array<int, array{name: string, amount: mixed, final_price: mixed}>
     */
    public static function items_del_carrito($cart, $commerce, $payment_method)
    {
        $online_payment_helper = new OnlinePaymentHelper($commerce, $payment_method, AjustesDeClienteHelper::recargo_web($cart));

        $envio_precio = EnvioCartHelper::precio_para_cobrar($cart);

        // Una forma propia "a convenir" no se cobra online: no viaja ningun item de envio. Tampoco la
        // que resulta gratis (por monto o por combo, mision truvari-carrito-entrega-pago): el precio
        // sale de `EnvioZonaPropiaHelper` con el carrito vivo, y con precio 0 no viaja ningun item.
        $zona_resuelta = is_null($envio_precio) ? EnvioZonaPropiaHelper::resolver_del_carrito($cart) : null;
        $delivery_zone = $zona_resuelta && !$zona_resuelta['a_convenir'] && $zona_resuelta['precio'] > 0
            ? ['price' => $zona_resuelta['precio']]
            : null;

        $cupon = $cart->cupon
            ? ['amount' => $cart->cupon->amount, 'percentage' => $cart->cupon->percentage]
            : null;

        $mapear = function ($item) {
            return [
                'name'        => $item->name,
                'amount'      => $item->pivot->amount,
                'final_price' => $item->pivot->price,
            ];
        };

        // withTrashed(): un articulo dado de baja con el carrito abierto no puede esfumarse del cobro.
        // Un renglon con cantidad 0 (esperando stock) no viaja: Mercado Pago rechaza items con quantity 0.
        $articles = $cart->articles()->withTrashed()->get()
            ->filter(fn ($item) => (float) $item->pivot->amount > 0)->map($mapear)->all();

        $promociones = $cart->promociones_vinoteca()->withTrashed()->get()->map($mapear)->all();

        // Detras de la guarda de esquema: sin `cart_combo` no hay combos que cobrar.
        $combos = ComboEsquemaHelper::disponible()
            ? $cart->combos()->withTrashed()->get()->map($mapear)->all()
            : [];

        return $online_payment_helper->setPrices($cupon, $delivery_zone, array_merge($articles, $promociones, $combos), $envio_precio);
    }

    /**
     * URL publica del webhook de Mercado Pago, armada desde el request y no desde `APP_URL`.
     *
     * En el shared hosting Laravel se sirve desde `/public` y `APP_URL` esta cargada sin ese
     * sufijo; `$request->root()` trae el esquema, el host y el base path REAL con el que llego este
     * request. Movida desde `MercadoPagoController::url_del_webhook()` (que delega aca) para que el
     * cobro con tarjeta use la misma formula.
     *
     * @param Request $request
     * @param int $commerce_id
     * @return string
     */
    public static function url_del_webhook(Request $request, $commerce_id)
    {
        return rtrim($request->root(), '/').'/api/mercado-pago/webhook?commerce_id='.(int) $commerce_id;
    }

    function getArticlePrice($article) {
        $price = $article['final_price'];
        if ($this->recargo_web_ajustado !== null) {
            $price = AjustesDeClienteHelper::precio_web($price, $this->recargo_web_ajustado);
        } elseif (!is_null($this->commerce->online_configuration->online_price_surchage)) {
            $price += $price * $this->commerce->online_configuration->online_price_surchage / 100;
            Log::info('Sumando recargo del comercio del '.$this->commerce->online_configuration->online_price_surchage);
        }
        if (!is_null($this->payment_method->surchage)) {
            $price += $price * $this->payment_method->surchage / 100;
            Log::info('Sumando recargo del '.$this->payment_method->surchage);
        }
        if (!is_null($this->payment_method->discount)) {
            $price -= $price * $this->payment_method->discount / 100;
            Log::info('Restado descuento del '.$this->payment_method->surchage);
        }
        return $price;
    }
    
}
