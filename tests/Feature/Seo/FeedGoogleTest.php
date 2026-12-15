<?php

namespace Tests\Feature\Seo;

use App\Bodega;
use App\Condition;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * GET /api/seo/feed-google/{commerce_id} (mision tienda-seo-ia, CA6 y CA7): el feed RSS 2.0
 * para Google Merchant Center (listados gratuitos de Shopping).
 *
 * Tests de aceptacion escritos ANTES de la implementacion: hoy la ruta no existe.
 */
class FeedGoogleTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaTiendaParaSeo;

    /** Namespace de los campos g: de Merchant Center. */
    const NS_G = 'http://base.google.com/ns/1.0';

    protected function setUp(): void
    {
        parent::setUp();
        $this->armarComercio();
        Cache::flush();
    }

    /**
     * El feed parseado, validando 200, application/xml y XML bien formado (cache vacia antes de pedirlo).
     *
     * @return \SimpleXMLElement
     */
    protected function feed()
    {
        Cache::flush();
        $respuesta = $this->get('/api/seo/feed-google/'.$this->comercio->id.'?sitio='.urlencode('https://mitienda.test'));
        $respuesta->assertStatus(200);
        $this->assertStringStartsWith('application/xml', $respuesta->headers->get('Content-Type'));

        $previo = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($respuesta->getContent());
        $errores = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previo);

        $this->assertNotFalse($xml, 'El feed tiene que ser XML valido: '.json_encode($errores));
        $this->assertSame('rss', $xml->getName());
        $this->assertContains(self::NS_G, $xml->getNamespaces(true));
        return $xml;
    }

    /**
     * El <item> cuyo g:id es el del articulo, o null.
     *
     * @param  \SimpleXMLElement  $xml
     * @param  \App\Article  $articulo
     * @return \SimpleXMLElement|null
     */
    protected function item($xml, $articulo)
    {
        foreach ($xml->channel->item as $item) {
            if ((string) $item->children(self::NS_G)->id === (string) $articulo->id) {
                return $item;
            }
        }
        return null;
    }

    /** CA6: un articulo completo sale con todos sus campos g:. */
    public function test_ca6_item_completo()
    {
        $bodega = Bodega::create(['name' => 'Sottano', 'user_id' => $this->comercio->id]);
        $articulo = $this->articulo('COLOSSO ROSE', [
            'final_price' => 94000,
            'stock'       => 5,
            'bodega_id'   => $bodega->id,
            'bar_code'    => '7791234567898',
        ]);
        $this->imagen($articulo, 'https://cdn.test/a.jpg');

        $item = $this->item($this->feed(), $articulo);

        $this->assertNotNull($item, 'El articulo con imagen, precio y stock tiene que estar en el feed.');
        $g = $item->children(self::NS_G);
        $this->assertSame('Colosso Rose', (string) $item->title);
        $this->assertSame('94000.00 ARS', (string) $g->price);
        $this->assertSame('in_stock', (string) $g->availability);
        $this->assertSame('new', (string) $g->condition);
        $this->assertSame('Sottano', (string) $g->brand);
        $this->assertSame('7791234567898', (string) $g->gtin);
        $this->assertCount(0, $g->identifier_exists);
        $this->assertSame('https://cdn.test/a.jpg', (string) $g->image_link);
        $this->assertSame('https://mitienda.test/articulos/'.$articulo->slug.'/'.$this->comercio->id, (string) $item->link);
    }

    /** CA7: sin imagen no entra; sin marca ni GTIN valido entra con identifier_exists=no. */
    public function test_ca7_exclusiones_y_producto_sin_identificadores()
    {
        $sin_imagen = $this->articulo('Sin Imagen Feed');

        $sin_identificadores = $this->articulo('Sin Identificadores', ['bar_code' => '7790000000011']);
        $this->imagen($sin_identificadores, 'https://cdn.test/b.jpg');

        $xml = $this->feed();

        $this->assertNull($this->item($xml, $sin_imagen));
        $item = $this->item($xml, $sin_identificadores);
        $this->assertNotNull($item, 'Sin marca ni GTIN valido el articulo igual va al feed.');
        $g = $item->children(self::NS_G);
        $this->assertSame('no', (string) $g->identifier_exists);
        $this->assertCount(0, $g->gtin);
    }

    /** CA7: con precios solo para registrados el feed sale vacio pero valido. */
    public function test_ca7_sin_precio_publico_el_feed_sale_vacio()
    {
        $articulo = $this->articulo('Privado Feed');
        $this->imagen($articulo, 'https://cdn.test/c.jpg');
        $this->visibilidad('only_registered', 1);

        $xml = $this->feed();

        $this->assertCount(0, $xml->channel->item);
    }

    /** CA7: la condicion "Usado" del articulo sale como used. */
    public function test_ca7_condicion_usado()
    {
        $condicion = Condition::create(['num' => '2', 'name' => 'Usado', 'user_id' => $this->comercio->id]);
        $articulo = $this->articulo('Articulo Usado', ['condition_id' => $condicion->id]);
        $this->imagen($articulo, 'https://cdn.test/d.jpg');

        $item = $this->item($this->feed(), $articulo);

        $this->assertNotNull($item);
        $this->assertSame('used', (string) $item->children(self::NS_G)->condition);
    }
}
