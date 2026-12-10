<?php

namespace App\Http\Controllers;

use App\Buyer;
use App\BuyerVehicle;
use App\Http\Controllers\Helpers\BuyerVehicleHelper;
use App\Http\Controllers\Helpers\ContextoDeComercio;
use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * «Mis vehículos» del comprador (misión tienda-mis-vehiculos-y-equivalencias, 10/12/2026).
 *
 * Calcado de `BuyerAddressController`. Rutas bajo `auth:buyer` (routes/api.php), y sólo para una CUENTA
 * (`Buyer::es_cuenta()`): la ficha que deja un checkout de invitado también abre el guard `buyer`, pero no
 * tiene libreta de vehículos y responde 422 `sin_cuenta`.
 *
 * ── El alcance ────────────────────────────────────────────────────────────────────────────────
 *
 * El comercio es SIEMPRE `$buyer->user_id` y nunca sale de la URL ni del cuerpo; todo se acota por el
 * `buyer_id` de la SESIÓN. Un vehículo de otro comprador responde 404 (no 403): para quien pregunta, no existe.
 *
 * ── Lo que escribe, con el comprador bloqueado ───────────────────────────────────────────────
 *
 * Alta, edición y baja corren en una transacción que toma `lockForUpdate` sobre la fila del comprador y
 * después sobre sus vehículos (`bloquear()`), por la misma razón que las direcciones: con cero filas el
 * candado de `buyer_vehicles` es sólo de hueco y dos altas simultáneas terminan en deadlock.
 *
 * ── Contrato con tienda-spa ───────────────────────────────────────────────────────────────────
 *
 *   GET    /api/buyer/vehicles        200 {models: [...]}   predeterminado primero, después la más nueva
 *   POST   /api/buyer/vehicles        201 {model}           el primero queda predeterminado
 *   PUT    /api/buyer/vehicles/{id}   200 {model}           sólo `alias` y/o `is_default: true`
 *   DELETE /api/buyer/vehicles/{id}   200 {models: [...]}   si era el predeterminado, el más nuevo pasa a serlo
 *
 *   401                                           sin sesión (middleware auth:buyer)
 *   422 {codigo: 'sin_vehiculos', message}        la base o el comercio no tienen autopartes
 *   422 {codigo: 'sin_cuenta', message}           la sesión es de una ficha de invitado
 *   422 {codigo: 'vehiculo', message, errors?}    validación, ids de otro comercio o tope de 10
 *   404 {message}                                 no existe o es de otro comprador
 */
class BuyerVehicleController extends Controller
{
    /**
     * Lista los vehículos del comprador de la sesión.
     *
     * @return JsonResponse
     */
    public function index(): JsonResponse
    {
        if ($corte = $this->sin_vehiculos()) {
            return $corte;
        }

        return response()->json(['models' => $this->vehicles_of_buyer()], 200);
    }

    /**
     * Guarda un vehículo nuevo del comprador.
     *
     * @param Request $request
     * @return JsonResponse 201 {model}; 422 con `codigo`.
     */
    public function store(Request $request): JsonResponse
    {
        if ($corte = $this->sin_vehiculos()) {
            return $corte;
        }

        $buyer = $this->buyer();
        $normalized = BuyerVehicleHelper::normalize_new($request->only([
            'alias', 'brand_id', 'model_id', 'version_id', 'brand_text', 'model_text', 'version_text', 'year', 'plate',
        ]), (int) $buyer->user_id);
        if ($normalized['errors'] !== []) {
            return $this->con_errores($normalized['errors']);
        }

        $wants_default = $this->wants_default($request);

        // null = se llegó al tope (se decide adentro del candado, con la cuenta que vale).
        $vehicle = DB::transaction(function () use ($buyer, $normalized, $wants_default) {
            $current = $this->bloquear($buyer->id, $buyer->user_id);
            if ($current->count() >= BuyerVehicleHelper::MAX_PER_BUYER) {
                return null;
            }

            // El primer vehículo queda predeterminado sin que nadie lo pida.
            $is_default = $current->count() === 0 || $wants_default;
            if ($is_default) {
                $this->desmarcar_las_demas($current, null);
            }

            return BuyerVehicle::create(array_merge($normalized['data'], [
                'buyer_id' => $buyer->id,
                // El comercio del comprador: los vehículos son por tienda, como el comprador.
                'user_id' => $buyer->user_id,
                'is_default' => $is_default,
            ]));
        });

        if ($vehicle === null) {
            return response()->json([
                'codigo' => 'vehiculo',
                'message' => 'Ya tenés '.BuyerVehicleHelper::MAX_PER_BUYER.' vehículos guardados. Borrá alguno para agregar otro.',
            ], 422);
        }

        return response()->json(['model' => $this->payload_of($vehicle->fresh())], 201);
    }

    /**
     * Edita un vehículo: sólo el alias y el predeterminado. Para cambiar el auto se borra y se agrega.
     * `is_default: false` sobre el predeterminado se ignora: siempre hay uno mientras haya vehículos.
     *
     * @param Request $request
     * @param mixed   $id
     * @return JsonResponse 200 {model}; 404 si no es del comprador; 422 si el alias es inválido.
     */
    public function update(Request $request, $id): JsonResponse
    {
        if ($corte = $this->sin_vehiculos()) {
            return $corte;
        }

        $vehicle = $this->vehicle_of_buyer($id);
        if ($vehicle === null) {
            return $this->no_existe();
        }

        // El alias nuevo se valida antes de tocar la base.
        $errors = [];
        $changes_alias = $request->exists('alias');
        $alias = $changes_alias ? BuyerVehicleHelper::normalize_alias($request->input('alias'), $errors) : null;
        if ($errors !== []) {
            return $this->con_errores($errors);
        }

        $wants_default = $this->wants_default($request);

        $vehicle = DB::transaction(function () use ($vehicle, $changes_alias, $alias, $wants_default) {
            $current = $this->bloquear($vehicle->buyer_id, $vehicle->user_id);

            // La fila releída adentro del candado: el `is_default` que vale es el de ahora.
            $vehicle = $current->firstWhere('id', $vehicle->id);
            if ($vehicle === null) {
                // La borró otro request mientras este esperaba el candado.
                return null;
            }

            if ($wants_default && !$vehicle->is_default) {
                $this->desmarcar_las_demas($current, $vehicle->id);
                $vehicle->is_default = true;
            }

            if ($changes_alias) {
                $vehicle->alias = $alias;
            }

            $vehicle->save();

            return $vehicle;
        });

        if ($vehicle === null) {
            return $this->no_existe();
        }

        return response()->json(['model' => $this->payload_of($vehicle->fresh())], 200);
    }

    /**
     * Borra un vehículo del comprador. Si era el predeterminado, el más nuevo pasa a serlo.
     *
     * @param mixed $id
     * @return JsonResponse 200 {models}; 404 si no es del comprador.
     */
    public function destroy($id): JsonResponse
    {
        if ($corte = $this->sin_vehiculos()) {
            return $corte;
        }

        $vehicle = $this->vehicle_of_buyer($id);
        if ($vehicle === null) {
            return $this->no_existe();
        }

        DB::transaction(function () use ($vehicle) {
            $current = $this->bloquear($vehicle->buyer_id, $vehicle->user_id);
            $vehicle = $current->firstWhere('id', $vehicle->id);
            if ($vehicle === null) {
                // La borró otro request mientras este esperaba el candado: no queda nada que hacer.
                return;
            }

            $was_default = (bool) $vehicle->is_default;
            $vehicle->delete();

            if ($was_default) {
                // Las filas ya están bloqueadas por `bloquear()`: esta lectura no compite con nadie.
                $next = BuyerVehicle::where('user_id', $vehicle->user_id)->where('buyer_id', $vehicle->buyer_id)
                    ->orderBy('id', 'DESC')->first();
                if ($next !== null) {
                    $next->is_default = true;
                    $next->save();
                }
            }
        });

        // La lista que queda (con el predeterminado nuevo, si cambió): la SPA no tiene que adivinarla.
        return response()->json(['models' => $this->vehicles_of_buyer()], 200);
    }

    /**
     * Toma el candado del comprador y devuelve sus vehículos, también bloqueados. Va SIEMPRE adentro de una
     * transacción. Ver el docblock de la clase.
     *
     * Filtra por `user_id` además de `buyer_id` para usar el índice `bv_owner_buyer_idx(user_id, buyer_id)`: sin
     * el comercio el motor recorre la tabla entera y el `FOR UPDATE` bloquearía filas de otros compradores.
     *
     * @param int $buyer_id
     * @param int $commerce_id Comercio del comprador.
     * @return \Illuminate\Database\Eloquent\Collection
     */
    private function bloquear($buyer_id, $commerce_id)
    {
        Buyer::where('id', $buyer_id)->lockForUpdate()->first();

        return BuyerVehicle::where('user_id', $commerce_id)->where('buyer_id', $buyer_id)->lockForUpdate()->get();
    }

    /**
     * Corta si esta sesión no puede usar «Mis vehículos»: el comercio no tiene autopartes (o la base no tiene
     * el esquema), o el comprador de la sesión es una ficha de invitado y no una cuenta.
     *
     * @return JsonResponse|null
     */
    private function sin_vehiculos(): ?JsonResponse
    {
        $buyer = $this->buyer();
        $shop = $buyer === null ? null : ContextoDeComercio::comercio($buyer->user_id);

        if (!VehicleCompatibilityHelper::autoparts_enabled($shop)) {
            return response()->json([
                'codigo' => 'sin_vehiculos',
                'message' => 'Esta tienda todavía no permite guardar vehículos.',
            ], 422);
        }

        if (!$buyer->es_cuenta()) {
            return response()->json([
                'codigo' => 'sin_cuenta',
                'message' => 'Iniciá sesión con tu cuenta para guardar vehículos.',
            ], 422);
        }

        return null;
    }

    /**
     * Los vehículos del comprador de la sesión con la forma del contrato: el predeterminado primero y después
     * el más nuevo.
     *
     * @return array
     */
    private function vehicles_of_buyer(): array
    {
        $vehicles = BuyerVehicle::where('user_id', $this->buyer()->user_id)->where('buyer_id', $this->buyerId())
            ->orderBy('is_default', 'DESC')->orderBy('updated_at', 'DESC')->orderBy('id', 'DESC')->get();

        return BuyerVehicleHelper::payloads($vehicles, ContextoDeComercio::comercio($this->buyer()->user_id));
    }

    /**
     * Un vehículo con la forma del contrato.
     *
     * @param BuyerVehicle $vehicle
     * @return array
     */
    private function payload_of(BuyerVehicle $vehicle): array
    {
        return BuyerVehicleHelper::payloads([$vehicle], ContextoDeComercio::comercio($this->buyer()->user_id))[0];
    }

    /**
     * El vehículo del comprador de la sesión, o null si no existe o es de otro (también con un id no numérico).
     *
     * @param mixed $id
     * @return BuyerVehicle|null
     */
    private function vehicle_of_buyer($id): ?BuyerVehicle
    {
        if (!is_numeric($id)) {
            return null;
        }

        return BuyerVehicle::where('id', (int) $id)->where('user_id', $this->buyer()->user_id)->where('buyer_id', $this->buyerId())->first();
    }

    /**
     * Saca la marca de predeterminado a los demás (los ya bloqueados por `bloquear()`). Uno por uno con
     * `save()`, que sí actualiza `updated_at`: por eso «el más nuevo» (al borrar el predeterminado) se decide por
     * `id` descendente y no por `updated_at`, que reflejaría quién se desmarcó último.
     *
     * @param \Illuminate\Database\Eloquent\Collection $current
     * @param int|null                                 $except_id
     * @return void
     */
    private function desmarcar_las_demas($current, $except_id): void
    {
        foreach ($current as $other) {
            if (!$other->is_default || ($except_id !== null && (int) $other->id === (int) $except_id)) {
                continue;
            }

            $other->is_default = false;
            $other->save();
        }
    }

    /**
     * ¿El request pide que el vehículo quede como predeterminado?
     *
     * @param Request $request
     * @return bool
     */
    private function wants_default(Request $request): bool
    {
        return filter_var($request->input('is_default'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * 422 de validación con los errores por campo.
     *
     * @param array $errors
     * @return JsonResponse
     */
    private function con_errores(array $errors): JsonResponse
    {
        return response()->json([
            'codigo' => 'vehiculo',
            'message' => 'Revisá los datos del vehículo.',
            'errors' => $errors,
        ], 422);
    }

    /**
     * 404 de un vehículo inexistente o ajeno.
     *
     * @return JsonResponse
     */
    private function no_existe(): JsonResponse
    {
        return response()->json(['message' => 'No encontramos ese vehículo.'], 404);
    }
}
