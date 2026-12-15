<?php

namespace Tests\Feature\Seo;

use App\Address;
use App\Bodega;
use App\Cepa;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * JSON-LD enriquecido de /api/seo/pagina (mision tienda-seo-ia, CA8 y CA9): Product con marca,
 * GTIN, categoria, propiedades, condicion y vendedor; Store con redes, ubicacion y zona de servicio.
 *
 * Tests de aceptacion escritos ANTES de la implementacion: hoy esos campos no se publican.
 */
class JsonLdEnriquecidoTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaTiendaParaSeo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armarComercio();
        Address::where('user_id', $this->comercio->id)->delete();
        Cache::flush();
    }

    /**
     * Crea la sucursal principal del comercio del test.
     *
     * @param  array  $columnas  Columnas de addresses que pisan las de default.
     * @return \App\Address
     */
    protected function sucursal(array $columnas = [])
    {
        return Address::create(array_merge([
            'user_id'         => $this->comercio->id,
            'street'          => 'Principal',
            'street_number'   => 'Mariano Larra 2506',
            'city'            => 'Córdoba',
            'province'        => 'Córdoba',
            'default_address' => 1,
        ], $columnas));
    }

    /**
     * El JSON-LD Product de la ficha de un articulo.
     *
     * @param  \App\Article  $articulo
     * @return array
     */
    protected function product($articulo)
    {
        $pagina = $this->pagina('/articulos/'.$articulo->slug.'/'.$this->comercio->id);
        $product = $this->jsonLd($pagina, 'Product');
        $this->assertNotNull($product);
        return $product;
    }

    /** CA8: marca (bodega si no hay marca), GTIN, sku, categoria, propiedades, condicion y vendedor. */
    public function test_ca8_product_enriquecido()
    {
        $categoria = $this->categoria('Vinos');
        $sub = $this->subcategoria($categoria, 'Rosados');
        $bodega = Bodega::create(['name' => 'Sottano', 'user_id' => $this->comercio->id]);
        $articulo = $this->articulo('COLOSSO ROSE', [
            'final_price'     => 94000,
            'bar_code'        => '7791234567898',
            'bodega_id'       => $bodega->id,
            'category_id'     => $categoria->id,
            'sub_category_id' => $sub->id,
        ]);
        $this->imagen($articulo, 'https://cdn.test/a.jpg');

        $product = $this->product($articulo);

        $this->assertSame(['@type' => 'Brand', 'name' => 'Sottano'], $product['brand']);
        $this->assertSame('7791234567898', $product['gtin']);
        $this->assertSame('7791234567898', $product['sku']);
        $this->assertSame($categoria->name.' > '.$sub->name, $product['category']);
        $this->assertContains(
            ['@type' => 'PropertyValue', 'name' => 'Bodega', 'value' => 'Sottano'],
            $product['additionalProperty']
        );
        $this->assertSame('https://schema.org/NewCondition', $product['offers']['itemCondition']);
        $this->assertSame(['@type' => 'Organization', 'name' => 'Vinoteca Test'], $product['offers']['seller']);
    }

    /** CA8: con marca Y bodega, brand es la marca (y la cepa va como propiedad). */
    public function test_ca8_con_marca_y_bodega_brand_es_la_marca()
    {
        $marca = $this->marca('Marca Propia');
        $bodega = Bodega::create(['name' => 'Sottano', 'user_id' => $this->comercio->id]);
        $cepa = Cepa::create(['name' => 'Malbec', 'user_id' => $this->comercio->id]);
        $articulo = $this->articulo('Con Marca', ['brand_id' => $marca->id, 'bodega_id' => $bodega->id, 'cepa_id' => $cepa->id]);

        $product = $this->product($articulo);

        $this->assertSame(['@type' => 'Brand', 'name' => $marca->name], $product['brand']);
        $this->assertContains(['@type' => 'PropertyValue', 'name' => 'Cepa', 'value' => 'Malbec'], $product['additionalProperty']);
    }

    /** CA8: un bar_code que no es GTIN valido no se publica como gtin pero sigue siendo el sku (como hoy). */
    public function test_ca8_bar_code_invalido_sin_gtin_y_con_sku()
    {
        $articulo = $this->articulo('Codigo Invalido', ['bar_code' => '7790000000011', 'bodega_id' => Bodega::create(['name' => 'Otra', 'user_id' => $this->comercio->id])->id]);

        $product = $this->product($articulo);

        $this->assertSame('7790000000011', $product['sku']);
        $this->assertArrayNotHasKey('gtin', $product);
        // Prueba de que el test no es vacuo: lo nuevo (brand por bodega) si tiene que estar.
        $this->assertSame(['@type' => 'Brand', 'name' => 'Otra'], $product['brand']);
    }

    /** CA9: el Store publica redes, coordenadas, mapa, zona de servicio y descripcion; la address no cambia. */
    public function test_ca9_store_enriquecido()
    {
        $this->sucursal(['lat' => '-31.4201', 'lng' => '-64.1888']);
        $this->configurar([
            'instagram' => 'https://www.instagram.com/vinoteca',
            'facebook'  => 'https://www.facebook.com/vinoteca',
        ]);

        $pagina = $this->pagina('/');
        $store = $this->jsonLd($pagina, 'Store');

        $this->assertSame(['https://www.instagram.com/vinoteca', 'https://www.facebook.com/vinoteca'], $store['sameAs']);
        $this->assertSame(['@type' => 'GeoCoordinates', 'latitude' => -31.4201, 'longitude' => -64.1888], $store['geo']);
        $this->assertStringStartsWith('https://www.google.com/maps/search/?api=1&query=-31.4201,-64.1888', $store['hasMap']);
        $this->assertSame(['@type' => 'City', 'name' => 'Córdoba'], $store['areaServed']);
        $this->assertSame($pagina['descripcion'], $store['description']);
        $this->assertSame([
            '@type'           => 'PostalAddress',
            'addressCountry'  => 'AR',
            'streetAddress'   => 'Mariano Larra 2506',
            'addressLocality' => 'Córdoba',
            'addressRegion'   => 'Córdoba',
        ], $store['address']);
    }

    /** CA9: coordenadas en cero o vacias no publican geo ni hasMap (y las redes validas siguen). */
    public function test_ca9_coordenadas_en_cero_o_vacias_no_publican_geo()
    {
        $direccion = $this->sucursal(['lat' => '-31.4201', 'lng' => '-64.1888']);
        $this->configurar(['instagram' => 'https://www.instagram.com/vinoteca']);

        $con_geo = $this->jsonLd($this->pagina('/'), 'Store');
        $this->assertArrayHasKey('geo', $con_geo, 'Con coordenadas validas el Store tiene geo.');

        foreach ([['0', '0'], ['', ''], [null, null]] as $par) {
            $direccion->update(['lat' => $par[0], 'lng' => $par[1]]);
            Cache::flush();

            $store = $this->jsonLd($this->pagina('/'), 'Store');

            $this->assertArrayNotHasKey('geo', $store);
            $this->assertArrayNotHasKey('hasMap', $store);
            $this->assertArrayHasKey('sameAs', $store);
        }
    }
}
