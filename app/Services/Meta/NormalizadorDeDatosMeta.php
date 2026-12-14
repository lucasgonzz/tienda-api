<?php

namespace App\Services\Meta;

/**
 * Normaliza y hashea (SHA-256) los datos personales del comprador como los pide la API de
 * conversiones de Meta (misión meta-campanas-agente, ETAPA E2).
 *
 * Es un PORTE de las reglas de `admin-api/app/Services/AudienciasMetaService.php` (mismo
 * normalizador que usan las audiencias de E1): así el hash de un teléfono o un mail es el mismo
 * en las listas de clientes y en los eventos del píxel, y Meta les hace match a las mismas
 * personas. Si se toca una regla acá, hay que tocarla también en el admin (y viceversa).
 *
 * Meta pide el hash de em, ph y external_id; la IP y el user agent NO se hashean.
 */
class NormalizadorDeDatosMeta
{
    /**
     * SHA-256 del mail sin espacios y en minúsculas.
     *
     * @param string|null $email El mail crudo.
     * @return string|null Null si no parece un mail.
     */
    public static function hash_email($email): ?string
    {
        // Sin espacios y en minúsculas: así lo exige Meta antes de hashear.
        $limpio = mb_strtolower((string) preg_replace('/\s+/u', '', (string) $email), 'UTF-8');

        if ($limpio === '' || strpos($limpio, '@') === false) {
            return null;
        }

        return hash('sha256', $limpio);
    }

    /**
     * SHA-256 del teléfono normalizado como pide Meta: sólo dígitos, con código de país, sin `+`.
     *
     * @param string|null $telefono El teléfono crudo.
     * @return string|null Null si no queda un número usable.
     */
    public static function hash_telefono($telefono): ?string
    {
        $normalizado = self::normalizar_telefono($telefono);

        return $normalizado !== null ? hash('sha256', $normalizado['con_9']) : null;
    }

    /**
     * SHA-256 de la variante sin el 9 de un celular argentino (`54` + los 10 dígitos).
     *
     * @param string|null $telefono El teléfono crudo.
     * @return string|null Null si no es un celular argentino (o no encaja).
     */
    public static function hash_telefono_sin_9($telefono): ?string
    {
        $normalizado = self::normalizar_telefono($telefono);

        return $normalizado !== null && $normalizado['sin_9'] !== null ? hash('sha256', $normalizado['sin_9']) : null;
    }

    /**
     * SHA-256 de un identificador propio (por ejemplo el id del comprador), sin espacios y en
     * minúsculas. Meta lo usa como `external_id`.
     *
     * @param string|int|null $identificador El identificador crudo.
     * @return string|null Null si está vacío.
     */
    public static function hash_external_id($identificador): ?string
    {
        $limpio = mb_strtolower(trim((string) $identificador), 'UTF-8');

        return $limpio === '' ? null : hash('sha256', $limpio);
    }

    /**
     * El teléfono como lo pide Meta (sólo dígitos, con código de país, sin `+`).
     *
     * La regla, en orden:
     *   (a) Si el crudo empieza con `+` o `00` y el código de país no es 54: internacional tal cual
     *       (sólo dígitos, sin el `00`), entre 8 y 15 dígitos.
     *   (b) Argentino (sin prefijo internacional, o con `+54`/`0054`): se saca el 0 inicial y
     *       - 10 dígitos: `549` + los 10;
     *       - 12 dígitos con un «15» después de una característica de 2, 3 o 4 dígitos que, quitado,
     *         deja 10: `549` + esos 10 (si más de una característica deja números distintos, es
     *         ambiguo y no se adivina);
     *       - `54` + 10: `549` + los 10; `549` + 10: tal cual; `54` + 12 con el 15: igual que el caso del 15.
     *   (c) Lo que no encaja en nada de eso no se adivina: devuelve null.
     *
     * @param string|null $telefono El teléfono crudo.
     * @return array<string, string|null>|null `con_9` (el número para Meta) y `sin_9` (`54` + los 10 de
     *         un celular argentino; null para un internacional). Null si está vacío o no encaja.
     */
    public static function normalizar_telefono($telefono): ?array
    {
        $crudo = trim((string) $telefono);

        if ($crudo === '') {
            return null;
        }

        // Sólo los dígitos del crudo.
        $digitos = (string) preg_replace('/\D+/', '', $crudo);

        if (strpos($crudo, '+') === 0 || strpos($crudo, '00') === 0) {
            if (strpos($crudo, '00') === 0) {
                $digitos = (string) substr($digitos, 2);
            }

            // Internacional que no es argentino: se deja tal cual si tiene un largo razonable.
            if (strpos($digitos, '54') !== 0) {
                $largo = strlen($digitos);

                return ($largo >= 8 && $largo <= 15) ? ['con_9' => $digitos, 'sin_9' => null] : null;
            }
        } elseif (strpos($digitos, '0') === 0) {
            // Prefijo de discado nacional.
            $digitos = (string) substr($digitos, 1);
        }

        $diez = self::diez_digitos_argentinos($digitos);

        if ($diez === null) {
            return null;
        }

        return ['con_9' => '549' . $diez, 'sin_9' => '54' . $diez];
    }

    /**
     * Los 10 dígitos (característica + número) de un celular argentino, o null si no encaja.
     *
     * @param string $digitos Ya sin el 0 inicial.
     * @return string|null
     */
    private static function diez_digitos_argentinos(string $digitos): ?string
    {
        $largo = strlen($digitos);

        if ($largo === 13 && strpos($digitos, '549') === 0) {
            return substr($digitos, 3);
        }

        if ($largo === 12 && strpos($digitos, '54') === 0) {
            return substr($digitos, 2);
        }

        if ($largo === 14 && strpos($digitos, '54') === 0) {
            return self::sacar_el_15(substr($digitos, 2));
        }

        if ($largo === 10) {
            return $digitos;
        }

        if ($largo === 12) {
            return self::sacar_el_15($digitos);
        }

        return null;
    }

    /**
     * Saca el «15» de un número local de 12 dígitos (característica de 2, 3 o 4 + 15 + número). Si más
     * de una característica posible deja números distintos, es ambiguo: null.
     *
     * @param string $doce Los 12 dígitos.
     * @return string|null Los 10 dígitos.
     */
    private static function sacar_el_15(string $doce): ?string
    {
        if (strlen($doce) !== 12) {
            return null;
        }

        // Cada característica posible (2, 3 o 4 dígitos) que deja un «15» justo después.
        $candidatos = [];

        foreach ([2, 3, 4] as $largo_caracteristica) {
            if (substr($doce, $largo_caracteristica, 2) === '15') {
                $candidatos[] = substr($doce, 0, $largo_caracteristica) . substr($doce, $largo_caracteristica + 2);
            }
        }

        $candidatos = array_values(array_unique($candidatos));

        return count($candidatos) === 1 ? $candidatos[0] : null;
    }
}
