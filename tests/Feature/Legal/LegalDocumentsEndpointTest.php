<?php

namespace Tests\Feature\Legal;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * GET /api/legal-documents/{commerce_id} (mision tienda-legales-devoluciones, CA1, CA4, CA5, CA6 y CA12):
 * contrato del endpoint que consume tienda-spa y contenido de los tres documentos por defecto.
 */
class LegalDocumentsEndpointTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaComercioParaLegales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armarComercioLegal();
        $this->identidadFiscal();
    }

    /** CA1: los tres documentos, con la forma del contrato 2b. */
    public function test_devuelve_los_tres_documentos_con_su_forma()
    {
        $respuesta = $this->documentos();

        $this->assertSame(1, $respuesta['version']);
        $this->assertEqualsCanonicalizing(
            ['display_name', 'legal_name', 'tax_id', 'address', 'email', 'phone'],
            array_keys($respuesta['commerce'])
        );
        $this->assertEqualsCanonicalizing(
            ['terminos-y-condiciones', 'politica-de-privacidad', 'politica-de-devoluciones'],
            array_keys($respuesta['documents'])
        );

        $titulos = [
            'terminos-y-condiciones'   => 'Términos y condiciones',
            'politica-de-privacidad'   => 'Política de privacidad',
            'politica-de-devoluciones' => 'Política de devoluciones y cambios',
        ];
        foreach ($titulos as $slug => $titulo) {
            $documento = $respuesta['documents'][$slug];
            $this->assertSame($slug, $documento['slug']);
            $this->assertSame($titulo, $documento['title']);
            $this->assertNotSame('', trim($documento['summary']));
            $this->assertLessThanOrEqual(160, mb_strlen($documento['summary'], 'UTF-8'), 'El resumen de '.$slug.' sirve de meta description (<=160).');
            $this->assertSame('2026-12-18', $documento['updated_at']);
            $this->assertSame('18 de diciembre de 2026', $documento['updated_label']);
            $this->assertGreaterThanOrEqual(3, count($documento['sections']), 'Secciones de '.$slug);
            foreach ($documento['sections'] as $seccion) {
                $this->assertNotSame('', (string) ($seccion['id'] ?? ''));
                $this->assertNotSame('', (string) ($seccion['title'] ?? ''));
                $this->assertIsArray($seccion['paragraphs']);
                $this->assertIsArray($seccion['items']);
            }
        }
    }

    /** CA1: un comercio que no existe es un 404 con mensaje. */
    public function test_comercio_inexistente_es_404()
    {
        $respuesta = $this->getJson('/api/legal-documents/999999999');

        $respuesta->assertStatus(404);
        $this->assertSame('El comercio no tiene tienda online.', $respuesta->json('message'));
    }

    /** CA4: la politica de devoluciones cubre el caso Truvari con el texto por defecto. */
    public function test_politica_de_devoluciones_cubre_el_caso_truvari()
    {
        $documento = $this->documento($this->documentos(), 'politica-de-devoluciones');
        $texto = $this->textoDeDocumento($documento);

        $arrepentimiento = $this->textoDeSeccion($this->seccion($documento, 'arrepentimiento'));
        $this->assertStringContainsString('10 días corridos', $arrepentimiento);
        $this->assertStringContainsString('artículo 34', $arrepentimiento);
        $this->assertStringContainsString('Ley 24.240', $arrepentimiento);

        $this->assertStringContainsString('envase original cerrado', $texto);
        $this->assertStringContainsString('en el estado en que lo recibiste', $texto);
        $this->assertStringContainsString('corre por nuestra cuenta', $texto);
        $this->assertStringContainsString('mismo medio de pago', $texto);
        $this->assertStringContainsString('24 horas', $texto);
        $this->assertStringContainsString('código', $texto);
        $this->assertStringContainsString('No hace falta que tengas una cuenta', $texto);
        $this->assertStringContainsString('ventas@mitienda.test', $texto, 'Usa el mail real del comercio.');

        $danado = $this->textoDeSeccion($this->seccion($documento, 'producto-danado'));
        $this->assertStringContainsString('te reconocemos su valor', $danado);
    }

    /** CA5: la privacidad trae las leyendas literales de la Ley 25.326. */
    public function test_privacidad_trae_las_leyendas_de_la_ley_25326()
    {
        $texto = $this->textoDeDocumento($this->documento($this->documentos(), 'politica-de-privacidad'));

        $this->assertStringContainsString('Ley 25.326', $texto);
        $this->assertStringContainsString('LA AGENCIA DE ACCESO A LA INFORMACIÓN PÚBLICA, en su carácter de Órgano de Control de la Ley N° 25.326,', $texto);
        $this->assertStringContainsString('a intervalos no inferiores a seis meses', $texto);
    }

    /** CA5: el pixel de Meta se nombra sólo con el interruptor prendido y un id valido. */
    public function test_el_pixel_de_meta_se_menciona_solo_si_esta_prendido()
    {
        $this->configurar(['meta_eventos_activos' => 1, 'meta_pixel_id' => '123456789012345']);
        $con_pixel = $this->textoDeDocumento($this->documento($this->documentos(), 'politica-de-privacidad'));
        $this->assertStringContainsString('píxel de Meta', $con_pixel);

        $this->configurar(['meta_eventos_activos' => 0, 'meta_pixel_id' => '123456789012345']);
        $apagado = $this->textoDeDocumento($this->documento($this->documentos(), 'politica-de-privacidad'));
        $this->assertStringNotContainsString('píxel de Meta', $apagado);

        $this->configurar(['meta_eventos_activos' => 1, 'meta_pixel_id' => 'abc']);
        $id_invalido = $this->textoDeDocumento($this->documento($this->documentos(), 'politica-de-privacidad'));
        $this->assertStringNotContainsString('píxel de Meta', $id_invalido);
    }

    /** CA6: con la extension vinoteca los terminos suman la prohibicion de vender a menores. */
    public function test_vinoteca_suma_la_prohibicion_a_menores()
    {
        $frase = 'Prohibida la venta de bebidas alcohólicas a menores de 18 años';

        $this->sinExtensionVinoteca();
        $sin = $this->textoDeDocumento($this->documento($this->documentos(), 'terminos-y-condiciones'));
        $this->assertStringNotContainsString($frase, $sin);

        $this->conExtensionVinoteca();
        $con = $this->textoDeDocumento($this->documento($this->documentos(), 'terminos-y-condiciones'));
        $this->assertStringContainsString($frase, $con);
    }

    /** CA12: /api/commerce/{id} no gana datos fiscales (no regresion del contrato publico). */
    public function test_api_commerce_no_publica_datos_fiscales()
    {
        $respuesta = $this->getJson('/api/commerce/'.$this->comercio->id)->assertStatus(200);
        $cuerpo = $respuesta->getContent();

        foreach (['legal_name', 'tax_id', 'razon_social', 'cuit'] as $clave) {
            $this->assertStringNotContainsString('"'.$clave.'"', $cuerpo, 'GET /api/commerce no puede publicar '.$clave);
        }
        $this->assertStringNotContainsString('20423548984', $cuerpo);
        $this->assertStringNotContainsString('20-42354898-4', $cuerpo);
    }
}
