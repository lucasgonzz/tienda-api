<?php

namespace App\Http\Controllers\Helpers\Legal;

use App\Http\Controllers\Helpers\Seo\SeoContexto;

/**
 * Los tres documentos legales por defecto de la tienda: términos y condiciones, política de
 * privacidad y política de devoluciones y cambios (misión tienda-legales-devoluciones).
 *
 * El texto vive acá, en un solo lugar, y lo usan dos consumidores: el endpoint
 * `GET /api/legal-documents/{id}` que dibuja tienda-spa y el prerender de `SeoPaginas` para
 * buscadores y Merchant. Cada documento es una estructura de datos (sin HTML): secciones con
 * `paragraphs` (renglones sueltos) e `items` (viñetas). Quien lo imprime en HTML escapa todo.
 *
 * Reglas de armado: un dato ausente saca la frase o la sección entera (nunca queda "null", una
 * llave sin resolver ni un valor inventado). Es un modelo general, no asesoramiento legal.
 */
class LegalDocuments
{
    /** Fecha de la versión del texto (ISO). */
    const VERSION_DATE = '2026-12-18';

    /** Fecha de la versión del texto, para leer. */
    const VERSION_LABEL = '18 de diciembre de 2026';

    /** Slugs de los documentos, en el orden en que se publican. */
    const SLUGS = ['terminos-y-condiciones', 'politica-de-privacidad', 'politica-de-devoluciones'];

    /** Títulos por slug. */
    const TITLES = [
        'terminos-y-condiciones'   => 'Términos y condiciones',
        'politica-de-privacidad'   => 'Política de privacidad',
        'politica-de-devoluciones' => 'Política de devoluciones y cambios',
    ];

    /** Enlace de la Ventanilla Única Federal de Defensa del Consumidor. */
    const CONSUMER_DEFENSE_URL = 'https://www.argentina.gob.ar/produccion/defensadelconsumidor/formulario';

    /** @var LegalCommerceData  Datos del comercio que se vuelcan en los textos. */
    private $data;

    /**
     * @param  LegalCommerceData  $data
     */
    function __construct(LegalCommerceData $data)
    {
        $this->data = $data;
    }

    /**
     * Los tres documentos indexados por slug.
     *
     * @return array<string, array>
     */
    function all()
    {
        $documents = [];
        foreach (self::SLUGS as $slug) {
            $documents[$slug] = $this->document($slug);
        }
        return $documents;
    }

    /**
     * Un documento por slug, o null si el slug no es legal.
     *
     * @param  string  $slug
     * @return array|null
     */
    function document($slug)
    {
        switch ($slug) {
            case 'terminos-y-condiciones':
                $summary = 'Condiciones de compra en la tienda online de '.$this->data->display_name.': precios, pagos, envíos, derecho de arrepentimiento y garantía.';
                $sections = $this->terms_sections();
                break;
            case 'politica-de-privacidad':
                $summary = 'Cómo '.$this->data->display_name.' cuida los datos personales que dejás en su tienda online, de acuerdo con la Ley 25.326.';
                $sections = $this->privacy_sections();
                break;
            case 'politica-de-devoluciones':
                $summary = 'Tenés 10 días corridos desde que recibís tu pedido para arrepentirte de una compra en '.$this->data->display_name.'. Cómo pedir una devolución o un cambio.';
                $sections = $this->returns_sections();
                break;
            default:
                return null;
        }

        return [
            'slug'          => $slug,
            'title'         => self::TITLES[$slug],
            // La descripción sirve de meta description: tope de 160 caracteres.
            'summary'       => SeoContexto::cortar($summary),
            'updated_at'    => self::VERSION_DATE,
            'updated_label' => self::VERSION_LABEL,
            'sections'      => $sections,
        ];
    }

    /**
     * Arma una sección del contrato.
     *
     * @param  string  $id  Ancla de la sección.
     * @param  string  $title
     * @param  array  $paragraphs  Renglones sueltos.
     * @param  array  $items  Viñetas.
     * @return array
     */
    private function section($id, $title, array $paragraphs, array $items = [])
    {
        return [
            'id'         => $id,
            'title'      => $title,
            'paragraphs' => array_values($paragraphs),
            'items'      => array_values($items),
        ];
    }

    /**
     * Quién es el comercio: nombre + razón social (si es distinta) + CUIT + domicilio, sólo con lo
     * que está cargado.
     *
     * @return string
     */
    private function identity()
    {
        $text = $this->data->display_name;
        $legal_name = $this->data->legal_name;
        if (!is_null($legal_name) && mb_strtolower($legal_name, 'UTF-8') !== mb_strtolower($text, 'UTF-8')) {
            $text .= ', cuya razón social es '.$legal_name;
        }
        if (!is_null($this->data->tax_id)) {
            $text .= ', CUIT '.$this->data->tax_id;
        }
        if (!is_null($this->data->address)) {
            $text .= ', con domicilio en '.$this->data->address;
        }
        return $text;
    }

    /**
     * Los canales de contacto en una frase ("por mail a X o por WhatsApp o teléfono al Y"), o
     * remite a la sección Contacto si el comercio no cargó ninguno.
     *
     * @return string
     */
    private function channels()
    {
        $channels = [];
        if (!is_null($this->data->email)) {
            $channels[] = 'por mail a '.$this->data->email;
        }
        if (!is_null($this->data->phone)) {
            $channels[] = 'por WhatsApp o teléfono al '.$this->data->phone;
        }
        if (!count($channels)) {
            return 'desde la sección Contacto de esta tienda';
        }
        return implode(' o ', $channels);
    }

    /**
     * Secciones de los términos y condiciones.
     *
     * @return array
     */
    private function terms_sections()
    {
        $channels = $this->channels();

        $sections = [
            $this->section('quienes-somos', 'Quiénes somos', [
                'Esta tienda online es de '.$this->identity().'.',
                'Estos términos y condiciones regulan el uso de la tienda y las compras que hagas en ella. Al navegarla o hacer un pedido los aceptás; si no estás de acuerdo, te pedimos que no la uses.',
                'Para cualquier consulta, escribinos '.$channels.'.',
            ]),
            $this->section('tu-cuenta', 'Tu cuenta', [
                'Para comprar puede hacer falta que te registres con datos verdaderos y actualizados. Tu clave es personal: no la compartas. Si ves un uso de tu cuenta que no reconocés, avisanos.',
                'Podés pedir la baja de tu cuenta cuando quieras, por los mismos medios de contacto.',
            ]),
            $this->section('productos-y-precios', 'Productos, precios y stock', [
                'Los precios, las promociones y la disponibilidad son los que ves en la tienda al confirmar el pedido, en pesos argentinos.',
                'Las fotos son ilustrativas: el producto puede tener diferencias menores de presentación, envase o etiqueta.',
                'Si después de confirmar tu pedido un producto se queda sin stock o tiene un error evidente de precio, te avisamos y elegís si seguir con el resto o cancelar; si ya pagaste, te devolvemos el importe completo por el mismo medio de pago.',
            ]),
            $this->section('pedidos', 'Cómo se hace un pedido', [
                'Elegís los productos, la forma de entrega y la forma de pago, y confirmás el pedido. Antes de confirmar te mostramos el total a pagar, con el costo de envío si corresponde.',
                'Te avisamos que recibimos tu pedido. Queda firme cuando lo confirmamos y, si corresponde, cuando se acredita el pago.',
            ]),
            $this->section('pagos', 'Pagos', [
                'Las formas de pago disponibles son las que aparecen al confirmar el pedido. Los pagos con tarjeta o billetera virtual los procesa la empresa de pagos que elijas: no vemos ni guardamos los datos de tu tarjeta.',
                'Si un pago no se acredita, el pedido queda pendiente hasta que se acredite o se cancele.',
            ]),
            $this->section('envios', 'Envíos y retiro', [
                'Las formas de entrega que ofrece la tienda, su costo y su plazo estimado se informan antes de confirmar el pedido.',
                'Cuando recibas el pedido, revisalo. Si algo llegó dañado, en mal estado o no es lo que pediste, avisanos y lo resolvemos como dice nuestra Política de devoluciones y cambios.',
            ]),
            $this->section('arrepentimiento', 'Derecho de arrepentimiento', [
                'Podés arrepentirte de tu compra dentro de los 10 días corridos desde que recibiste el producto, sin dar motivos y sin costo, como establece el artículo 34 de la Ley 24.240 de Defensa del Consumidor.',
                'Para hacerlo, usá el Botón de arrepentimiento del pie de la tienda o escribinos '.$channels.'. Los detalles están en nuestra Política de devoluciones y cambios.',
            ]),
        ];

        // Venta de bebidas alcohólicas: sólo si el comercio tiene la extensión vinoteca.
        if ($this->data->sells_alcohol) {
            $sections[] = $this->section('bebidas-alcoholicas', 'Venta de bebidas alcohólicas', [
                'Prohibida la venta de bebidas alcohólicas a menores de 18 años (Ley 24.788). Al comprar declarás ser mayor de 18 años; al entregar el pedido podemos pedir un documento y no entregarlo si quien lo recibe es menor de edad.',
                'Beber con moderación.',
            ]);
        }

        $sections[] = $this->section('garantia', 'Garantía', [
            'Los productos nuevos no consumibles tienen la garantía legal del artículo 11 de la Ley 24.240 (tres meses desde la entrega), además de la que dé el fabricante.',
        ]);
        $sections[] = $this->section('datos-personales', 'Tus datos personales', [
            'Tratamos tus datos como explica nuestra Política de privacidad, de acuerdo con la Ley 25.326 de Protección de los Datos Personales.',
        ]);
        $sections[] = $this->section('cambios-en-los-terminos', 'Cambios en estos términos', [
            'Podemos actualizar estos términos. Vale la versión publicada en esta página, con su fecha de actualización, y los cambios no afectan a los pedidos ya confirmados.',
        ]);
        $sections[] = $this->section('ley-aplicable', 'Ley aplicable y reclamos', [
            'Estos términos se rigen por las leyes de la República Argentina. Ante un conflicto, son competentes los tribunales del domicilio del consumidor.',
            'Podés hacernos un reclamo '.$channels.', o presentarlo ante la autoridad de Defensa del Consumidor, por ejemplo en la Ventanilla Única Federal: '.self::CONSUMER_DEFENSE_URL,
        ]);

        return $sections;
    }

    /**
     * Secciones de la política de privacidad.
     *
     * @return array
     */
    private function privacy_sections()
    {
        $channels = $this->channels();

        // Cookies: la mención del píxel de Meta sólo aparece si está prendido con un id válido.
        $cookies = ['La tienda guarda en tu navegador datos mínimos (cookies y almacenamiento local) para mantener tu sesión y tu carrito.'];
        if ($this->data->uses_meta_pixel) {
            $cookies[] = 'También usamos el píxel de Meta (Facebook e Instagram) para medir visitas y compras y para mostrar anuncios. Podés bloquear estas cookies desde la configuración de tu navegador.';
        }

        return [
            $this->section('responsable', 'Quién es responsable de tus datos', [
                'El responsable de la base de datos de esta tienda es '.$this->identity().'.',
                'Para cualquier consulta sobre tus datos, escribinos '.$channels.'.',
            ]),
            // "número de identificación fiscal" y no "CUIT": sin CUIT cargado el texto no lo nombra.
            $this->section('que-datos', 'Qué datos juntamos', [], [
                'Los que cargás al registrarte o al comprar: nombre y apellido, mail, teléfono, dirección de entrega y, si pedís factura, tu DNI o tu número de identificación fiscal.',
                'Los de tus pedidos: productos, importes, forma de pago y de entrega. No guardamos los datos de tu tarjeta: los procesa la empresa de pagos.',
                'Datos técnicos de la navegación (dispositivo, navegador y páginas visitadas), para que la tienda funcione y para mejorarla.',
            ]),
            $this->section('para-que', 'Para qué los usamos', [], [
                'Para preparar y entregar tus pedidos y avisarte en qué estado están.',
                'Para responder tus consultas y reclamos.',
                'Para facturar y cumplir con nuestras obligaciones legales.',
                'Para mejorar la tienda.',
                'Para mandarte novedades y promociones, sólo si nos diste tu consentimiento. Podés darte de baja cuando quieras.',
            ]),
            $this->section('con-quien', 'Con quién los compartimos', [
                'Sólo con quienes intervienen en tu compra: la empresa de pagos que elijas, la empresa de envíos si pediste envío, y ComercioCity, el proveedor de la plataforma de esta tienda, que los trata por cuenta nuestra y sólo para prestar el servicio. No vendemos tus datos. También podemos entregarlos si lo ordena una autoridad competente.',
            ]),
            $this->section('cookies', 'Cookies y medición', $cookies),
            $this->section('seguridad', 'Cómo los cuidamos y por cuánto tiempo', [
                'Aplicamos medidas de seguridad razonables para proteger tus datos. Los guardamos mientras tengas tu cuenta o durante el tiempo que exija la ley, por ejemplo para la documentación de las ventas.',
            ]),
            $this->section('tus-derechos', 'Tus derechos', [
                'Podés pedirnos acceso, rectificación, actualización o supresión de tus datos escribiéndonos '.$channels.'. Respondemos los pedidos de acceso dentro de los 10 días corridos y los de rectificación, actualización o supresión dentro de los 5 días hábiles (artículos 14 y 16 de la Ley 25.326).',
                'El titular de los datos personales tiene la facultad de ejercer el derecho de acceso a los mismos en forma gratuita a intervalos no inferiores a seis meses, salvo que se acredite un interés legítimo al efecto conforme lo establecido en el artículo 14, inciso 3 de la Ley Nº 25.326.',
                'LA AGENCIA DE ACCESO A LA INFORMACIÓN PÚBLICA, en su carácter de Órgano de Control de la Ley N° 25.326, tiene la atribución de atender las denuncias y reclamos que interpongan quienes resulten afectados en sus derechos por incumplimiento de las normas vigentes en materia de protección de datos personales.',
            ]),
            $this->section('menores', 'Menores de edad', [
                'Para registrarte y comprar tenés que ser mayor de 18 años.',
            ]),
            $this->section('cambios-en-la-politica', 'Cambios en esta política', [
                'Podemos actualizar esta política. Vale la versión publicada en esta página, con su fecha de actualización.',
            ]),
        ];
    }

    /**
     * Secciones de la política de devoluciones y cambios.
     *
     * @return array
     */
    private function returns_sections()
    {
        $channels = $this->channels();

        return [
            $this->section('arrepentimiento', 'Derecho de arrepentimiento (10 días)', [
                'Podés arrepentirte de una compra hecha en esta tienda dentro de los 10 días corridos desde que recibiste el producto, o desde la compra si es posterior, sin tener que explicar el motivo. Es un derecho que te da el artículo 34 de la Ley 24.240 de Defensa del Consumidor y no se puede renunciar.',
                'El envío de vuelta corre por nuestra cuenta: arrepentirte no te cuesta nada.',
            ]),
            $this->section('como-pedirla', 'Cómo pedir la devolución', [
                'Escribinos '.$channels.' con tu nombre, el número de pedido y los productos que querés devolver. No hace falta que tengas una cuenta en la tienda.',
                'Dentro de las 24 horas te respondemos con un código que identifica tu pedido de arrepentimiento y coordinamos cómo retirar el producto o dónde entregarlo.',
            ]),
            $this->section('estado-del-producto', 'En qué estado tiene que estar el producto', [
                'Te pedimos que lo devuelvas sin uso, en su envase original cerrado y en el estado en que lo recibiste, con sus accesorios y etiquetas.',
                'Por ley no se pueden devolver por arrepentimiento los productos hechos a tu medida o según tus indicaciones, ni los que por su naturaleza no pueden devolverse o se deterioran rápido, como alimentos o bebidas abiertos (artículo 1116 del Código Civil y Comercial).',
            ]),
            $this->section('reintegro', 'Reintegro del dinero', [
                'Te devolvemos el importe completo que pagaste, incluido el envío si lo pagaste, por el mismo medio de pago que usaste, dentro de los 10 días corridos desde que recibimos el producto. Lo que tarde en verse en tu cuenta depende de tu banco, tarjeta o billetera virtual.',
            ]),
            $this->section('producto-danado', 'Si un producto llega dañado o en mal estado', [
                'Si un producto te llega roto, dañado, en mal estado o vencido, o no es el que pediste, avisanos '.$channels.' apenas lo recibas y, si podés, mandanos una foto, así te reconocemos su valor: te enviamos uno igual sin costo o te devolvemos lo que pagaste por él, como prefieras.',
            ]),
            $this->section('cambios', 'Cambios', [
                'Si preferís cambiar un producto por otro, escribinos dentro de los mismos 10 días corridos y lo coordinamos según la disponibilidad. El producto tiene que estar en las mismas condiciones que para una devolución; si el nuevo tiene otro precio, se ajusta la diferencia.',
            ]),
            $this->section('garantia', 'Garantía', [
                'Los productos nuevos no consumibles tienen además la garantía legal del artículo 11 de la Ley 24.240.',
            ]),
            $this->section('reclamos', 'Reclamos', [
                'Si no quedaste conforme, podés presentar un reclamo ante la autoridad de Defensa del Consumidor, por ejemplo en la Ventanilla Única Federal: '.self::CONSUMER_DEFENSE_URL,
            ]),
        ];
    }
}
