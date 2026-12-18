<?php

namespace Tests\Feature\Legal;

use App\Address;
use App\ExtencionEmpresa;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seo\ArmaTiendaParaSeo;

/**
 * Fixture compartido por los tests de los textos legales (mision tienda-legales-devoluciones).
 *
 * Reusa el comercio del fixture de SEO (`ArmaTiendaParaSeo`: `company_name` "Vinoteca Test", sitio
 * `mitienda.test`, mail `ventas@mitienda.test`) y suma helpers para lo que los documentos legales
 * leen de la base compartida: `afip_information`, sucursales, extension `vinoteca` y pixel de Meta.
 *
 * ⚠️ tienda-api no tiene migraciones: todo corre dentro de `DatabaseTransactions` sobre la base de
 * testing de la mision, asi que lo que se crea o se borra aca se deshace solo al terminar cada test.
 */
trait ArmaComercioParaLegales
{
    use ArmaTiendaParaSeo;

    /**
     * Deja el comercio del fixture sin identidad fiscal ni sucursales (se parte de cero) y con la
     * cache vacia, para que ningun test lea una respuesta de otro.
     *
     * @return void
     */
    protected function armarComercioLegal()
    {
        $this->armarComercio();
        DB::table('afip_information')->where('user_id', $this->comercio->id)->delete();
        Address::where('user_id', $this->comercio->id)->delete();
        Cache::flush();
    }

    /**
     * Crea una identidad fiscal del comercio y la sucursal principal que la apunta con
     * `default_afip_information_id` (la regla con la que el comercio elige su identidad "principal").
     *
     * @param  array  $columnas  Columnas de afip_information que pisan los valores por defecto.
     * @param  array  $sucursal  Columnas de la sucursal principal que pisan los valores por defecto.
     * @return int  Id de la fila de afip_information.
     */
    protected function identidadFiscal(array $columnas = [], array $sucursal = [])
    {
        $afip_id = DB::table('afip_information')->insertGetId(array_merge([
            'razon_social'        => 'Bebidas del Centro S.R.L.',
            'cuit'                => '20423548984',
            'domicilio_comercial' => 'Av. Colón 1234, Córdoba',
            'user_id'             => $this->comercio->id,
        ], $columnas));

        Address::create(array_merge([
            'user_id'                    => $this->comercio->id,
            'street'                     => 'Principal',
            'default_address'            => 1,
            'default_afip_information_id' => $afip_id,
        ], $sucursal));

        Cache::flush();
        return $afip_id;
    }

    /**
     * Asigna al comercio la extension `vinoteca` (se busca por slug, sin hardcodear el id).
     *
     * @return void
     */
    protected function conExtensionVinoteca()
    {
        $id = ExtencionEmpresa::where('slug', 'vinoteca')->value('id');
        $this->assertNotNull($id, 'La base de testing tiene que traer la extension vinoteca sembrada.');
        $this->comercio->extencions()->detach($id);
        $this->comercio->extencions()->attach($id);
        Cache::flush();
    }

    /**
     * Le saca al comercio la extension `vinoteca`, por si el fixture ya la traia.
     *
     * @return void
     */
    protected function sinExtensionVinoteca()
    {
        $id = ExtencionEmpresa::where('slug', 'vinoteca')->value('id');
        if (!is_null($id)) {
            $this->comercio->extencions()->detach($id);
        }
        Cache::flush();
    }

    /**
     * Pide GET /api/legal-documents/{id} y devuelve el JSON, validando que sea un 200.
     *
     * @param  int|null  $commerce_id  Por defecto el comercio del fixture.
     * @return array
     */
    protected function documentos($commerce_id = null)
    {
        Cache::flush();
        return $this->getJson('/api/legal-documents/'.($commerce_id ?: $this->comercio->id))
            ->assertStatus(200)
            ->json();
    }

    /**
     * Un documento del endpoint por su slug.
     *
     * @param  array  $respuesta
     * @param  string  $slug
     * @return array
     */
    protected function documento(array $respuesta, $slug)
    {
        $this->assertArrayHasKey($slug, $respuesta['documents'] ?? [], 'La respuesta trae el documento '.$slug);
        return $respuesta['documents'][$slug];
    }

    /**
     * Una seccion de un documento por su id.
     *
     * @param  array  $documento
     * @param  string  $id
     * @return array
     */
    protected function seccion(array $documento, $id)
    {
        foreach ($documento['sections'] as $seccion) {
            if ($seccion['id'] === $id) {
                return $seccion;
            }
        }
        $this->fail('El documento '.$documento['slug'].' no tiene la seccion '.$id);
    }

    /**
     * Todo el texto de una seccion (titulo, parrafos e items) en un solo string.
     *
     * @param  array  $seccion
     * @return string
     */
    protected function textoDeSeccion(array $seccion)
    {
        return $seccion['title']."\n".implode("\n", $seccion['paragraphs'])."\n".implode("\n", $seccion['items']);
    }

    /**
     * Todo el texto de un documento (resumen, titulo y todas sus secciones) en un solo string.
     *
     * @param  array  $documento
     * @return string
     */
    protected function textoDeDocumento(array $documento)
    {
        $texto = $documento['title']."\n".$documento['summary'];
        foreach ($documento['sections'] as $seccion) {
            $texto .= "\n".$this->textoDeSeccion($seccion);
        }
        return $texto;
    }

    /**
     * El texto de los tres documentos juntos.
     *
     * @param  array  $respuesta
     * @return string
     */
    protected function textoDeTodo(array $respuesta)
    {
        $texto = '';
        foreach ($respuesta['documents'] as $documento) {
            $texto .= "\n".$this->textoDeDocumento($documento);
        }
        return $texto;
    }

    /**
     * Cadenas que jamas pueden aparecer en los textos (datos de terceros y placeholders sin resolver).
     *
     * @return array<int, string>
     */
    protected function cadenasProhibidas()
    {
        return ['30-71198576-6', 'Sucre', 'Pinocho', 'Oferente', 'Portal', 'contacto@', 'www.Vinoteca', 'null', 'undefined', '{', '}'];
    }

    /**
     * Falla si el texto contiene alguna cadena prohibida.
     *
     * @param  string  $texto
     * @return void
     */
    protected function assertSinCadenasProhibidas($texto)
    {
        foreach ($this->cadenasProhibidas() as $cadena) {
            $this->assertStringNotContainsString($cadena, $texto, 'No puede aparecer "'.$cadena.'".');
        }
    }
}
