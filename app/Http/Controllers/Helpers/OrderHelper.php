<?php

namespace App\Http\Controllers\Helpers;

use App\Buyer;
use App\Cart;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\ComboEsquemaHelper;
use App\Http\Controllers\Helpers\UserHelper;
use App\Order;
use App\Payment;
use App\User;


class OrderHelper {

    static function getBuyerId($request) {
        $buyer_id = null;
        $commerce = ContextoDeComercio::comercio($request->commerce_id);
        if (!$commerce->online_configuration->register_to_buy) {
            if (!isset($request->buyer['id'])) {
                $buyer = Buyer::create([
                    'name'   => $request->buyer['name'],
                    'email'  => $request->buyer['email'],
                    'phone'  => $request->buyer['phone'],
                ]);
                $buyer_id = $buyer->id;
            } else {
                $buyer_id = $request->buyer['id'];
            }
        } else {
            $buyer_id = UserHelper::buyerId();
        }
        return $buyer_id;
    }

    static function updateCurrentCart($cart, $order) {
        $cart = Cart::find($cart->id);
        if ($cart) {
            $cart->order_id = $order->id;
            $cart->save();
        }
    }

    // static function setArticlesKeyAndVariant($orders) {
    //     foreach ($orders as $order) {
    //         $order->articles = ArticleHelper::setArticlesKeyAndVariant($order->articles);
    //     }
    //     return $orders;
    // }

    static function getAddressId($cart) {
        return $cart->deliver ? $cart->address_id : null;
    }

    static function getPaymentMethodDiscount($cart) {
        return !is_null($cart->payment_method) && !is_null($cart->payment_method->discount) ? $cart->payment_method->discount : null;
    }

    static function getPaymentMethodSurchage($cart) {
        return !is_null($cart->payment_method) && !is_null($cart->payment_method->surchage) ? $cart->payment_method->surchage : null;
    }

    static function deleteOrderCart($cart) {
        if (!is_null($cart->order_id)) {
            $order = Order::find($cart->order_id);
            if (!is_null($order)) {
                $order->articles()->detach();
                $order->delete();
            }
        }
    }

    static function updateOrderPayment($cart, $order) {
        if ($cart['payment_method'] == 'tarjeta') {
            $payment = Payment::find($cart['payment_id']);
            $payment->order_id = $order->id;
            $payment->save();
        }
    }

    static function attachArticles($cart, $order, $dolar_blue, array $consultas = [], ?float $recargo_web_ajustado = null) {
        // Con el contrato nuevo dos variantes del mismo artículo son renglones distintos,
        // incluso si se apagó la opción con ese carrito todavía abierto.
        $distinguir_variantes = ConsultaStockHelper::hay_columna('article_order', 'stock_a_consultar');
        $cargados = [];
        if ($cart->articles->isNotEmpty()) {
            foreach ($order->articles()->get(['articles.id']) as $existente) {
                $clave = $distinguir_variantes
                    ? ConsultaStockHelper::clave_linea($existente->id, $existente->pivot->variant_id)
                    : $existente->id;
                $cargados[$clave] = true;
            }
        }
        foreach ($cart->articles as $article) {
            // Un renglon esperando stock (cantidad 0 con faltante) no viaja al pedido.
            if (CartStockNoticeHelper::es_linea_esperando_stock($article->pivot)) {
                continue;
            }
            // Log::info('cart pivot price: '.$article->pivot->price);
            $price = $article->pivot->price;
            $user = ContextoDeComercio::comercio($order->user_id);
            if ($recargo_web_ajustado !== null) {
                $price = AjustesDeClienteHelper::precio_web($price, $recargo_web_ajustado);
            } elseif (!is_null($user->online_configuration->online_price_surchage)) {
                $price += $price * (float)$user->online_configuration->online_price_surchage / 100;
            }

            $clave_linea = ConsultaStockHelper::clave_linea($article->id, $article->pivot->variant_id);
            $clave = $distinguir_variantes ? $clave_linea : $article->id;
            if (!isset($cargados[$clave])) {
                $atributos = isset($consultas[$clave_linea]) ? ['stock_a_consultar' => true] : [];
                $order->articles()->attach([$article->id => $atributos + [
                                                'amount'      => $article->pivot->amount,
                                                'cost'        => $article->pivot->cost,
                                                'notes'       => $article->pivot->notes,
                                                'price'       => $price,
                                                'variant_id'  => $article->pivot->variant_id,
                                            ]]);
                $cargados[$clave] = true;
            }
            // Log::info($article->name.' variant_id: '.$article->pivot->variant_id);
        }
    }

    static function attachPromocionesVinoteca($cart, $order, $dolar_blue, ?float $recargo_web_ajustado = null) {

        // La relación se llama promociones_vinoteca, pero su tabla real es promocion_vinotecas: no inferirla desde la relación.
        $cargadas = $cart->promociones_vinoteca->isEmpty() ? [] : array_fill_keys($order->promociones_vinoteca()->pluck('promocion_vinotecas.id')->all(), true);
        foreach ($cart->promociones_vinoteca as $promo) {

            $price = $recargo_web_ajustado === null ? $promo->pivot->price
                : AjustesDeClienteHelper::precio_web($promo->pivot->price, $recargo_web_ajustado);

            if (!isset($cargadas[$promo->id])) {
                $order->promociones_vinoteca()->attach([$promo->id => [
                                                'amount'      => $promo->pivot->amount,
                                                'cost'        => $promo->pivot->cost,
                                                'notes'       => $promo->pivot->notes,
                                                'price'       => $price,
                                            ]]);
                $cargadas[$promo->id] = true;
            }
            // Log::info($article->name.' variant_id: '.$article->pivot->variant_id);
        }
    }

    /**
     * Copia los combos del carrito al pedido (mision combos-y-rangos-de-precio, 16/9/2026).
     *
     * Calcado de `attachPromocionesVinoteca`, con dos diferencias a proposito:
     *
     *   - La guarda de esquema primero: sin `order_combo` esto seria un 500 con el comprador
     *     apretando "Confirmar compra". Ver `ComboEsquemaHelper`.
     *   - En los pedidos personalizados, registra el mismo precio del checkout. En los demás
     *     conserva el precio fijo del carrito, como hasta ahora.
     *
     * @param  \App\Cart  $cart
     * @param  \App\Order  $order
     * @return void
     */
    static function attachCombos($cart, $order, ?float $recargo_web_ajustado = null) {

        if (!ComboEsquemaHelper::disponible()) {
            return;
        }

        $cargados = $cart->combos->isEmpty() ? [] : array_fill_keys($order->combos()->pluck('combos.id')->all(), true);
        foreach ($cart->combos as $combo) {

            if (!isset($cargados[$combo->id])) {
                $price = $recargo_web_ajustado === null ? $combo->pivot->price
                    : AjustesDeClienteHelper::precio_web($combo->pivot->price, $recargo_web_ajustado);
                $order->combos()->attach([$combo->id => [
                                                'amount'      => $combo->pivot->amount,
                                                // Del MODELO y no del pivot, y medido: `Cart::combos()`
                                                // no trae `cost` en el `withPivot` —a proposito, para
                                                // no publicarle el costo al navegador—, asi que
                                                // `$combo->pivot->cost` es null y `order_combo.cost`
                                                // quedaba vacio. Es el mismo valor que escribio
                                                // `CartHelper::attach_combos` (`$modelo->cost`).
                                                // ⚠️ `attachPromocionesVinoteca` tiene el defecto que
                                                // esto evita: lee `$promo->pivot->cost`, que tampoco
                                                // esta en su withPivot. Queda denunciado, no se toca.
                                                'cost'        => $combo->cost,
                                                'notes'       => $combo->pivot->notes,
                                                'price'       => $price,
                                            ]]);
                $cargados[$combo->id] = true;
            }
        }
    }

    static function combo_ya_cargado($order, $combo) {
        $order->load('combos');
        $order_combo = $order->combos()->where('combo_id', $combo->id)->first();
        return !is_null($order_combo);
    }

    static function promo_ya_cargada($order, $promo) {
        $order->load('promociones_vinoteca');
        $order_promo = $order->promociones_vinoteca()->where('promocion_vinoteca_id', $promo->id)->first();
        return !is_null($order_promo);
    }

    static function articulo_ya_cargado($order, $article) {
        $order->load('articles');
        $order_article = $order->articles()->where('article_id', $article->id)->first();
        return !is_null($order_article);
    }
}
