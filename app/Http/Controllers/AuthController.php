<?php

namespace App\Http\Controllers;

use App\Buyer;
use App\Http\Controllers\Helpers\AjustesDeClienteHelper;
use App\Http\Controllers\Helpers\BuyerHelper;
use App\Http\Controllers\Helpers\TestBuyerAccessHelper;
use App\Http\Controllers\Helpers\TwilioHelper;
use App\Mail\PasswordReset;
use App\Notifications\VerificationCode;
use App\User;
use Carbon\Carbon;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use Twilio\Rest\Client;

class AuthController extends Controller
{

    function login(Request $request) {
    	if (Auth::guard('buyer')->attempt(['email' => $request->email, 'user_id' => $request->commerce_id, 'password' => $request->password], $request->remember)) {
            // Misión tiendas-comprador-prueba: un comprador de prueba sólo conserva la sesión con una
            // autorización vigente (si no, se corta y se audita). Para un comprador común no cambia nada.
            if (!TestBuyerAccessHelper::permitir_login(Auth::guard('buyer')->user(), $request)) {
                return response(null, 403);
            }
            $this->limpiarRastrosDeOtroComprador();
            $buyer = Self::getFullBuyer();
            return response()->json(['buyer' => $buyer], 200);
        }
        // Misión tiendas-comprador-prueba: audita el intento fallido de un email de prueba (otro comercio o clave mala).
        TestBuyerAccessHelper::auditar_login_fallido($request);
    	return response(null, 403);
    }

    /**
     * Ordena la sesion cuando alguien entra con su cuenta en este navegador.
     *
     * Auth::guard('buyer')->login() hace session->migrate(true), que regenera el id de sesion pero
     * CONSERVA los atributos. Eso es lo que le permite al invitado no perder su carrito al
     * identificarse en el checkout — y es justo lo que hay que ordenar cuando el que entra puede
     * ser otra persona.
     *
     * 🔴 La primera version de esto BORRABA la lista de carritos, y eso rompio la compra del
     * invitado que se loguea con su propia cuenta: 403 en PUT /api/carts y en POST /api/orders,
     * medido contra master por el revisor de merge. El traspaso resuelve los dos casos con un
     * criterio que no necesita adivinar quien es el humano; el detalle esta en el docblock de
     * CartOwnershipHelper::traspasarAlCompradorQueEntra.
     *
     * La identidad de checkout y la lista de pedidos SI se borran siempre: son de la compra
     * anterior y no tienen nada que hacer en la sesion de quien acaba de entrar.
     *
     * 🔴 Se llama SOLO desde el login de una cuenta (`login`; hasta el 14/10/2026 tambien desde el
     * login con Google, que se saco), nunca desde el
     * BuyerController@store del checkout de invitado: ahi no hay nada que ordenar y tocar la
     * sesion en el ultimo paso de la compra es todo riesgo y ningun beneficio.
     *
     * @return void
     */
    function limpiarRastrosDeOtroComprador() {
        \App\Http\Controllers\Helpers\CartOwnershipHelper::traspasarAlCompradorQueEntra($this->buyerId());

        session()->forget([
            self::CLAVE_CHECKOUT,
            self::CLAVE_PEDIDOS,
        ]);
    }

    /*
     * `social($provider, $commerce_id)` (login con Google por Laravel Socialite, con las
     * credenciales de cada comercio de online_configurations) se saco el 14/10/2026 junto con su
     * ruta y con GoogleLoginHelper (mision tiendas-demo-y-limpieza-tienda): la tienda ya no tiene
     * login social. Las columnas `google_*` de online_configurations y `buyers.provider_id` quedan.
     */

    function getFullBuyer($id = null) {
        if (is_null($id)) {
            $id = $this->buyerId();
        }
        $buyer = Buyer::where('id', $id)
                        // ->with('document')
                        ->withAll()
                        ->first();
        Self::setLastLogin($buyer);
        // Ajustes del cliente para el desplegable del nombre (login, registro y login social).
        // Va despues de setLastLogin a proposito y como relacion en memoria: ver el helper.
        AjustesDeClienteHelper::colgar_del_comprador($buyer);
        // $buyer = BuyerHelper::addMercadoPagoCards($buyer);
        return $buyer;
    }

    /**
     * Cierra la sesion del comprador desde el boton de salir del nav.
     *
     * 🔴 Hasta el 15/8/2026 esto solo hacia el logout del guard y NO invalidaba la sesion. Con la
     * titularidad del carrito viviendo en la sesion (CartOwnershipHelper), eso significaba que en
     * un dispositivo compartido —la tablet del negocio, la PC del local— el comprador que entraba
     * despues heredaba `carritos_propios` del anterior: podia modificarle y borrarle los carritos,
     * y lastCart le podia devolver el carrito abierto del otro con sus datos de checkout adentro.
     *
     * Lo mismo con la identidad de checkout: sin invalidar, despues de salir un POST /orders
     * seguia atribuyendole el pedido al comprador identificado en el checkout anterior.
     *
     * Se invalida igual que BuyerController@logout, que ya lo hacia bien.
     *
     * @return \Illuminate\Http\Response
     */
    function logout() {
    	Auth::guard('buyer')->logout();
        try {
            request()->session()->invalidate();
            request()->session()->regenerateToken();
        } catch (\Exception $e) {
            // Silenciar: si la sesion ya no existe, no hay nada que invalidar.
        }
    	return response(null, 200);
    }

    function register(Request $request) {
        $request->merge(['email' => is_string($request->email) ? strtolower(trim($request->email)) : $request->email]);
        $request->validate([
            'commerce_id' => 'required|integer|exists:users,id',
            'name' => 'required|string|max:128',
            'surname' => 'nullable|string|max:128',
            'phone' => 'required|string|max:128',
            'email' => 'required|string|email|max:110',
            'password' => 'required|string',
            'barrio' => 'nullable|string',
            'ciudad' => 'nullable|string',
            'address' => 'nullable|string|max:128',
        ], [
            // La instalación puede conservar las traducciones de Laravel sólo en inglés.
            // Estos errores llegan directamente al formulario: deben indicar qué corregir.
            'commerce_id.required' => 'No pudimos identificar la tienda. Volvé a abrirla e intentá de nuevo.',
            'commerce_id.integer' => 'La tienda no es válida. Volvé a abrirla e intentá de nuevo.',
            'commerce_id.exists' => 'La tienda no está disponible para registrarte. Contactá al comercio.',
            'name.required' => 'Ingresá tu nombre y apellido.',
            'name.string' => 'Revisá tu nombre y apellido: debe ser un texto.',
            'name.max' => 'El nombre y apellido no pueden superar los 128 caracteres.',
            'surname.string' => 'Revisá el apellido: debe ser un texto.',
            'surname.max' => 'El apellido no puede superar los 128 caracteres.',
            'phone.required' => 'Ingresá tu teléfono.',
            'phone.string' => 'Revisá el teléfono: debe ser un texto.',
            'phone.max' => 'El teléfono es demasiado largo. Revisá los datos ingresados.',
            'email.required' => 'Ingresá tu correo electrónico.',
            'email.string' => 'Ingresá un correo electrónico válido.',
            'email.email' => 'Ingresá un correo electrónico válido.',
            'email.max' => 'El correo electrónico no puede superar los 110 caracteres.',
            'password.required' => 'Ingresá una contraseña.',
            'password.string' => 'Revisá la contraseña: debe ser un texto.',
            'barrio.string' => 'Revisá el barrio: debe ser un texto.',
            'ciudad.string' => 'Revisá la ciudad: debe ser un texto.',
            'address.string' => 'Revisá la dirección: debe ser un texto.',
            'address.max' => 'La dirección no puede superar los 128 caracteres.',
        ]);
        // Ticket #201: si el comercio activó «confirmar contraseña al registrarse», se exige
        // `password_confirmation` igual a `password` ANTES de crear la cuenta. Apagada (por defecto,
        // o sin la columna en la base) el registro es el de siempre. No se usa la regla `confirmed`
        // de Laravel: pondría el error en `password`, con texto en inglés si faltan las traducciones,
        // y obligaría a mezclar una regla condicional con las de siempre. Sin `use`: nombre completo.
        if (\App\Http\Controllers\Helpers\RegistroDeCompradorHelper::exige_confirmar_password($request->commerce_id)) {
            \App\Http\Controllers\Helpers\RegistroDeCompradorHelper::validar_confirmacion_de_password($request);
        }
        if (strlen($this->getNumber($request->phone)) > 128) {
            throw ValidationException::withMessages(['phone' => 'El teléfono es demasiado largo. Revisá los datos ingresados.']);
        }
        $hash = bcrypt($request->password);
        try {
            $buyer = DB::transaction(function () use ($request, $hash) {
                // El login identifica por correo y comercio. El teléfono puede ser compartido:
                // nunca permite borrar o apropiarse de una cuenta, aunque su verificación esté pendiente.
                // El dueño serializa dos altas con el mismo correo sin exigir un índice nuevo a la base.
                DB::table('users')->where('id', $request->commerce_id)->lockForUpdate()->first(['id']);
                if (Buyer::where('user_id', $request->commerce_id)->where('email', $request->email)->exists()) {
                    throw ValidationException::withMessages(['email' => 'Ya hay una cuenta con este correo. Iniciá sesión o recuperá tu contraseña.']);
                }
                return Buyer::create([
                    'num' => $this->num('buyers', $request->commerce_id),
                    'name' => ucwords(strtolower($request->name)),
                    'surname' => ucwords(strtolower($request->surname ?? '')),
                    'barrio' => ucwords(strtolower($request->barrio ?? '')),
                    'ciudad' => ucwords(strtolower($request->ciudad ?? '')),
                    'address' => ucwords(strtolower($request->address ?? '')),
                    'phone' => $this->getNumber($request->phone),
                    'email' => $request->email,
                    'password' => $hash,
                    'verification_code' => null,
                    'user_id' => $request->commerce_id,
                ]);
            });
        } catch (QueryException $exception) {
            // Algunas instalaciones conservan el índice global antiguo hasta actualizar empresa.
            // No lo esquivamos borrando otra cuenta ni devolvemos un 500 que invite a reintentar.
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062 && strpos($exception->getMessage(), 'buyers_phone_unique') !== false) {
                throw ValidationException::withMessages(['phone' => 'No pudimos registrar este teléfono por una restricción de la tienda. Contactá al comercio.']);
            }
            throw $exception;
        }
        Auth::guard('buyer')->login($buyer);
        return response()->json(['buyer' => $buyer], 201);
    }

    function verifyCode(Request $request) {
        $buyer = Buyer::find($this->buyerId());
        if ($buyer->verification_code == $request->verification_code) {
            $buyer->verification_code = null;
            $buyer->save();
            return response()->json(['verified' => true], 200);
        } 
        return response()->json(['verified' => false], 200);
    }

    function resendVerificationCode(Request $request) {
        $buyer = Buyer::find($this->buyerId())
                        ->first();
        $commerce = User::find($buyer->user_id);
        $buyer->notify(new VerificationCode($buyer->verification_code, $commerce));
        // TwilioHelper::sendVerificationCode($this->getNumber($request->phone));  
        return response(null, 200);      
    }

    static function setLastLogin($buyer) {
        $buyer->last_login = Carbon::now();
        $buyer->save();
    }
}
