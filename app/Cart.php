<?php

namespace App;

use App\Http\Controllers\Helpers\ComboEsquemaHelper;
use App\Http\Controllers\Helpers\ConsultaStockHelper;
use Illuminate\Database\Eloquent\Model;

class Cart extends Model
{

	protected $guarded = [];
    protected $hidden = ['preferencia_online_emitida', 'ajustes_de_cliente_aplicados'];

    /**
     * Los tres json del envío por correo (misión zipnova-envios, 14/9/2026). Los escribe esta
     * tienda durante el checkout (`EnvioCartHelper`) y `OrderController@store` los copia al pedido.
     * Misma forma que en `empresa-api/app/Models/Cart.php`: la base es compartida.
     *
     * ⚠️ Las columnas las crea una migración de `empresa-api` y hay bases de clientes donde
     * todavía no están. Leer un atributo ausente devuelve null sin consultar nada, pero
     * ESCRIBIRLO revienta el UPDATE: por eso toda escritura pasa por `ZipnovaEsquemaHelper`.
     *
     * `envio_direccion` (misión formas-envio-direcciones-maps, 19/10/2026) es la foto de la
     * dirección de entrega elegida, con las claves de `BuyerAddress::snapshot()`. Mismo criterio:
     * la escribe `CartController::sync_direccion_envio()` solo detrás de
     * `DireccionesEsquemaHelper::disponible()`.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'envio_cotizacion' => 'array',
        'envio_opcion'     => 'array',
        'envio_destino'    => 'array',
        'envio_direccion'  => 'array',
        'preferencia_online_emitida' => 'boolean',
        'ajustes_de_cliente_aplicados' => 'boolean',
    ];

    /**
     * ⚠️ `combos` va detrás de su guarda de esquema, igual que `envio` en `Order`: la tabla
     * `cart_combo` la crea `empresa-api` y hay bases de clientes donde todavía no existe. Cargarla
     * de oficio sería un 500 en cada operación del carrito de esos clientes — o sea, la compra
     * caída entera. Ver `ComboEsquemaHelper`.
     */
    function scopeWithAll($query) {
        $query->with('cupon', 'articles.images', 'articles', 'articles.colors', 'articles.sizes', 'payment_method.type', 'payment_method.payment_method_installments', 'delivery_zone', 'promociones_vinoteca.images');

        if (ComboEsquemaHelper::disponible()) {
            $query->with(Combo::relaciones_para_la_tienda('combos.'));
        }
    }

    function articles() {
        $relacion = $this->belongsToMany('App\Article')->withPivot('price', 'amount', 'variant_id', 'amount_insuficiente', 'notes')->orderBy('name', 'ASC');
        if (ConsultaStockHelper::hay_columna('article_cart', 'stock_a_consultar')) {
            $relacion->withPivot('stock_a_consultar');
        }
        // Casilla "completar al reponer" del comprador (mision carritos-ajuste-stock): solo si la
        // base ya tiene la columna que crea empresa-api.
        if (ConsultaStockHelper::hay_columna('article_cart', 'completar_al_reponer')) {
            $relacion->withPivot('completar_al_reponer');
        }
        return $relacion;
    }

    function promociones_vinoteca() {
        return $this->belongsToMany('App\PromocionVinoteca')->withPivot('price', 'amount', 'notes');
    }

    /**
     * La tercera colección comprable del carrito, hermana de `promociones_vinoteca`.
     * Pivote `cart_combo` (el nombre por convención ya coincide).
     *
     * 🔴 Nunca se toca sin preguntarle antes a `ComboEsquemaHelper::disponible()`.
     */
    function combos() {
        return $this->belongsToMany('App\Combo')->withPivot('price', 'amount', 'notes');
    }

    function cupon() {
        return $this->belongsTo('App\Cupon');
    }

    function payment_method() {
        return $this->belongsTo('App\PaymentMethod');
    }

    function delivery_zone() {
        return $this->belongsTo('App\DeliveryZone');
    }
}
