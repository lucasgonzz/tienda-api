<?php

namespace App\Http\Controllers\Helpers\Legal;

use App\Http\Controllers\Helpers\CommerceHelper;
use App\User;
use Illuminate\Support\Facades\DB;

/**
 * Datos públicos del comercio que usan los textos legales (términos, privacidad y devoluciones).
 *
 * Misión tienda-legales-devoluciones. Reúne en un solo lugar lo que el comercio ya cargó en el ERP
 * (identidad fiscal, domicilio, mail, teléfono, extensión vinoteca, píxel de Meta) y lo deja listo
 * para publicar: un dato ausente o inválido queda en null, y `LegalDocuments` saca la frase entera
 * en vez de imprimir un hueco.
 *
 * 🔴 Esto NO se publica por `GET /api/commerce/{id}` (su lista blanca no se toca): sólo lo lee el
 * endpoint `GET /api/legal-documents/{id}` y el prerender SEO.
 */
class LegalCommerceData
{
    /** @var string  Nombre para mostrar: company_name, si no name, si no 'esta tienda'. */
    public $display_name = 'esta tienda';

    /** @var string|null  Razón social cargada en afip_information. */
    public $legal_name = null;

    /** @var string|null  CUIT válido con formato XX-XXXXXXXX-X. */
    public $tax_id = null;

    /** @var string|null  Domicilio comercial. */
    public $address = null;

    /** @var string|null  Mail público de contacto. */
    public $email = null;

    /** @var string|null  Teléfono público de contacto. */
    public $phone = null;

    /** @var bool  El comercio tiene la extensión `vinoteca` (vende bebidas alcohólicas). */
    public $sells_alcohol = false;

    /** @var bool  El píxel de Meta está prendido y con un id válido. */
    public $uses_meta_pixel = false;

    /**
     * Arma los datos a partir del comercio. Acepta el comercio con `addresses` y
     * `online_configuration` cargados (el de `SeoContexto::armar` sirve); lo que falte lo carga.
     *
     * @param  \App\User  $commerce
     * @return self
     */
    static function from_commerce(User $commerce)
    {
        $data = new self;

        // Nombre para mostrar (mismo criterio que la capa SEO, sin el "Tienda online" del final).
        $data->display_name = self::first_not_empty([$commerce->company_name, $commerce->name], 'esta tienda');

        // Identidad fiscal y domicilio: nunca deben tirar un 500 si la tabla cambia.
        try {
            $afip = self::resolve_afip_row($commerce);
        } catch (\Throwable $e) {
            $afip = null;
        }
        if (!is_null($afip)) {
            $legal_name = trim((string) $afip->razon_social);
            $data->legal_name = $legal_name !== '' ? $legal_name : null;
            $data->tax_id = self::format_tax_id($afip->cuit);
            $domicilio = trim((string) $afip->domicilio_comercial);
            $data->address = $domicilio !== '' ? $domicilio : null;
        }
        // Sin domicilio fiscal, vale el de la sucursal principal (calle, ciudad y provincia).
        if (is_null($data->address)) {
            $data->address = self::branch_address($commerce);
        }

        $config = $commerce->online_configuration;

        // Mail: el del pie de la tienda si es válido; si no, el del usuario si es válido.
        $data->email = self::valid_email([
            $config ? ($config->footer_contacto_email ?? null) : null,
            $commerce->email,
        ]);

        // Teléfono: el de consultas por WhatsApp; si no, el del usuario.
        $data->phone = self::first_not_empty([
            $config ? ($config->whatsapp_consultations_phone ?? null) : null,
            $commerce->phone,
        ], null);

        $data->sells_alcohol = CommerceHelper::hasExtencion('vinoteca', $commerce);

        // Píxel de Meta: misma regla que tienda-spa (interruptor prendido e id de 8 a 20 dígitos).
        if ($config) {
            $activo = ($config->meta_eventos_activos ?? null);
            $pixel_id = trim((string) ($config->meta_pixel_id ?? ''));
            $data->uses_meta_pixel = ($activo === true || $activo === 1 || $activo === '1')
                && preg_match('/^[0-9]{8,20}$/', $pixel_id) === 1;
        }

        return $data;
    }

    /**
     * Normaliza un CUIT: se queda con los dígitos y lo publica con formato `XX-XXXXXXXX-X` sólo si
     * son 11 y el dígito verificador (módulo 11) es correcto. Un CUIT mal cargado no se publica.
     *
     * @param  mixed  $raw  Valor tal como está cargado (con o sin guiones, puntos o espacios).
     * @return string|null
     */
    static function format_tax_id($raw)
    {
        // Sólo dígitos: descarta guiones, puntos y espacios.
        $digits = preg_replace('/\D/', '', (string) $raw);
        if (strlen($digits) !== 11) {
            return null;
        }

        // Pesos del dígito verificador del CUIT.
        $weights = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $sum = 0;
        foreach ($weights as $index => $weight) {
            $sum += ((int) $digits[$index]) * $weight;
        }
        $check = 11 - ($sum % 11);
        if ($check === 11) {
            $check = 0;
        } elseif ($check === 10) {
            $check = 9;
        }
        if ($check !== (int) $digits[10]) {
            return null;
        }

        return substr($digits, 0, 2).'-'.substr($digits, 2, 8).'-'.substr($digits, 10, 1);
    }

    /**
     * La fila de afip_information que identifica al comercio: la apuntada por la sucursal
     * principal; si no, la primera (por id) que tenga CUIT o razón social.
     *
     * @param  \App\User  $commerce
     * @return object|null
     */
    private static function resolve_afip_row(User $commerce)
    {
        // Sucursal principal (default_address = 1, si no la primera).
        $branch = self::main_branch($commerce);
        if (!is_null($branch) && !empty($branch->default_afip_information_id)) {
            $row = DB::table('afip_information')
                ->where('id', $branch->default_afip_information_id)
                ->where('user_id', $commerce->id)
                ->first();
            if (!is_null($row)) {
                return $row;
            }
        }

        // Respaldo: la primera identidad del comercio con algún dato fiscal.
        return DB::table('afip_information')
            ->where('user_id', $commerce->id)
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->whereNotNull('cuit')->where('cuit', '!=', '');
                })->orWhere(function ($q) {
                    $q->whereNotNull('razon_social')->where('razon_social', '!=', '');
                });
            })
            ->orderBy('id', 'ASC')
            ->first();
    }

    /**
     * La sucursal principal: la marcada `default_address` o, si ninguna, la primera.
     *
     * @param  \App\User  $commerce
     * @return \App\Address|null
     */
    private static function main_branch(User $commerce)
    {
        $branches = $commerce->addresses;
        if (!count($branches)) {
            return null;
        }
        $main = $branches->first(function ($branch) {
            return (int) $branch->default_address === 1;
        });
        return $main ?? $branches->first();
    }

    /**
     * Domicilio de la sucursal principal en una línea. `street` es el NOMBRE de la sucursal
     * (no un domicilio) y nunca se publica; sin domicilio ni ciudad no se publica nada.
     *
     * @param  \App\User  $commerce
     * @return string|null
     */
    private static function branch_address(User $commerce)
    {
        $branch = self::main_branch($commerce);
        if (is_null($branch)) {
            return null;
        }
        $street = trim((string) $branch->street_number);
        $city = trim((string) $branch->city);
        if ($street === '' && $city === '') {
            return null;
        }
        $parts = array_filter([$street, $city, trim((string) $branch->province)], function ($part) {
            return $part !== '';
        });
        return implode(', ', $parts);
    }

    /**
     * El primer mail válido de la lista.
     *
     * @param  array  $candidates
     * @return string|null
     */
    private static function valid_email(array $candidates)
    {
        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * El primer valor no vacío (recortado) de la lista, o el valor por defecto.
     *
     * @param  array  $candidates
     * @param  string|null  $default
     * @return string|null
     */
    private static function first_not_empty(array $candidates, $default)
    {
        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                return $candidate;
            }
        }
        return $default;
    }
}
