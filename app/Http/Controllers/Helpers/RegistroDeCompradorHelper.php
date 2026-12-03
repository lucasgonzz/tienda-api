<?php

namespace App\Http\Controllers\Helpers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Reglas opcionales del registro público de compradores (AuthController@register).
 *
 * Ticket de soporte #201: cada comercio puede pedir que el comprador escriba la contraseña
 * dos veces al crear su cuenta. La opción vive en `online_configurations.confirmar_password_al_registrarse`
 * (columna que crea empresa-api; tienda-api no tiene migraciones) y viene apagada.
 */
class RegistroDeCompradorHelper
{
    /** Mensaje cuando la confirmación falta o llega vacía. */
    const MENSAJE_FALTA = 'Repetí la contraseña en «Confirmar contraseña». Si no ves ese campo, recargá la página.';

    /** Mensaje cuando la confirmación no coincide con la contraseña. */
    const MENSAJE_DIFIERE = 'Las contraseñas no coinciden. Escribí la misma contraseña en los dos campos.';

    /**
     * Indica si el comercio pide confirmar la contraseña al registrarse.
     *
     * Lectura tolerante: sin comercio, sin fila de configuración, sin la columna (tienda nueva
     * contra un sistema todavía no actualizado) o con valor null, la opción cuenta como apagada.
     * No usa Schema::hasColumn: Eloquent no es estricto en este proyecto, así que leer un atributo
     * inexistente devuelve null sin consulta de esquema extra por cada registro.
     *
     * @param  mixed $commerce_id Id del comercio (users.id) que recibe el registro.
     * @return bool true sólo si la opción está prendida (valor 1).
     */
    public static function exige_confirmar_password($commerce_id)
    {
        // Comercio memorizado por request (o consultado en consola).
        $commerce = ContextoDeComercio::comercio($commerce_id);
        if (!$commerce) {
            return false;
        }

        // Fila de configuración online del comercio; puede no existir.
        $configuration = $commerce->online_configuration;
        if (!$configuration) {
            return false;
        }

        // Atributo ausente (columna inexistente) o null = apagada.
        $valor = $configuration->getAttribute('confirmar_password_al_registrarse');

        return (int) ($valor ?? 0) === 1;
    }

    /**
     * Valida que `password_confirmation` exista y coincida exactamente con `password`.
     * Sólo se llama con la opción activa. Debe correr ANTES de crear la cuenta.
     *
     * La comparación es exacta, sin trim ni normalización: TrimStrings excluye ambos campos, y un
     * espacio final cuenta como diferencia. Un string vacío llega como null (ConvertEmptyStringsToNull).
     *
     * @param  Request $request Pedido de registro.
     * @return void
     * @throws ValidationException 422 con el error bajo la clave `password_confirmation`.
     */
    public static function validar_confirmacion_de_password(Request $request)
    {
        // Confirmación enviada por el comprador (null si falta o venía vacía).
        $confirmacion = $request->input('password_confirmation');

        if (!is_string($confirmacion) || $confirmacion === '') {
            throw ValidationException::withMessages(['password_confirmation' => self::MENSAJE_FALTA]);
        }

        if ($confirmacion !== $request->input('password')) {
            throw ValidationException::withMessages(['password_confirmation' => self::MENSAJE_DIFIERE]);
        }
    }
}
