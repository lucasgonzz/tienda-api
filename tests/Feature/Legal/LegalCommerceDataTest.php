<?php

namespace Tests\Feature\Legal;

use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Datos del comercio que usan los textos legales (mision tienda-legales-devoluciones, CA2 y CA3):
 * identidad fiscal, domicilio, mail y telefono; y que un dato ausente se omite sin dejar placeholders.
 * Se prueba por el endpoint GET /api/legal-documents/{id}.
 */
class LegalCommerceDataTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaComercioParaLegales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armarComercioLegal();
    }

    /** CA2: razon social, CUIT y domicilio salen de la identidad que apunta la sucursal principal. */
    public function test_usa_la_identidad_fiscal_de_la_sucursal_principal()
    {
        // Otra identidad con id menor, que NO es la apuntada por la sucursal principal: no tiene que ganar.
        $this->identidadFiscal(['razon_social' => 'Otra Razon S.A.', 'cuit' => '30711985760', 'domicilio_comercial' => 'Calle Falsa 1']);
        \App\Address::where('user_id', $this->comercio->id)->delete();
        $this->identidadFiscal();

        $respuesta = $this->documentos();

        $this->assertSame('Bebidas del Centro S.R.L.', $respuesta['commerce']['legal_name']);
        $this->assertSame('20-42354898-4', $respuesta['commerce']['tax_id']);
        $this->assertSame('Av. Colón 1234, Córdoba', $respuesta['commerce']['address']);

        $quienes = $this->textoDeSeccion($this->seccion($this->documento($respuesta, 'terminos-y-condiciones'), 'quienes-somos'));
        $responsable = $this->textoDeSeccion($this->seccion($this->documento($respuesta, 'politica-de-privacidad'), 'responsable'));
        foreach ([$quienes, $responsable] as $texto) {
            $this->assertStringContainsString('Bebidas del Centro S.R.L.', $texto);
            $this->assertStringContainsString('20-42354898-4', $texto);
            $this->assertStringContainsString('Av. Colón 1234, Córdoba', $texto);
            $this->assertStringNotContainsString('Otra Razon', $texto);
        }
    }

    /** CA2: el mail del pie le gana al del usuario; sin el, vale el del usuario. */
    public function test_mail_del_pie_le_gana_al_del_usuario()
    {
        $this->identidadFiscal();

        $this->configurar(['footer_contacto_email' => 'hola@mitienda.test']);
        $con_pie = $this->documentos();
        $this->assertSame('hola@mitienda.test', $con_pie['commerce']['email']);
        $texto = $this->textoDeTodo($con_pie);
        $this->assertStringContainsString('hola@mitienda.test', $texto);
        $this->assertStringNotContainsString('ventas@mitienda.test', $texto);

        $this->configurar(['footer_contacto_email' => null]);
        $sin_pie = $this->documentos();
        $this->assertSame('ventas@mitienda.test', $sin_pie['commerce']['email']);
        $this->assertStringContainsString('ventas@mitienda.test', $this->textoDeTodo($sin_pie));
    }

    /** CA3: sin identidad fiscal, domicilio, mail ni telefono, todo es null y no queda ni un placeholder. */
    public function test_sin_datos_los_omite_sin_placeholders()
    {
        // Sucursal sin domicilio ni ciudad, y el comercio sin mail valido ni telefonos.
        \App\Address::create(['user_id' => $this->comercio->id, 'street' => 'Principal', 'default_address' => 1]);
        User::where('id', $this->comercio->id)->update(['email' => 'no-es-un-mail', 'phone' => null]);
        $this->configurar(['footer_contacto_email' => null, 'whatsapp_consultations_phone' => null]);

        $respuesta = $this->documentos();

        foreach (['legal_name', 'tax_id', 'address', 'email', 'phone'] as $clave) {
            $this->assertNull($respuesta['commerce'][$clave], 'commerce.'.$clave.' tiene que ser null.');
        }

        $texto = $this->textoDeTodo($respuesta);
        foreach (['CUIT', 'razón social', 'domicilio en', '@'] as $cadena) {
            $this->assertStringNotContainsString($cadena, $texto, 'No puede aparecer "'.$cadena.'".');
        }
        $this->assertSinCadenasProhibidas($texto);
        $this->assertStringContainsString('la sección Contacto de esta tienda', $texto);
    }

    /** CA3: un CUIT con el digito verificador mal no se publica. */
    public function test_cuit_invalido_no_se_publica()
    {
        $this->identidadFiscal(['cuit' => '30711985760']);

        $respuesta = $this->documentos();

        $this->assertNull($respuesta['commerce']['tax_id']);
        $this->assertStringNotContainsString('CUIT', $this->textoDeTodo($respuesta));
        $this->assertStringNotContainsString('30711985760', $this->textoDeTodo($respuesta));
    }
}
