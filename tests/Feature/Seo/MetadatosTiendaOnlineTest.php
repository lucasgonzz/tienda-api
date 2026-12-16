<?php

namespace Tests\Feature\Seo;

use App\Article;
use App\OnlineConfiguration;
use App\PriceType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Metadatos del comercio y de artículos servidos en el HTML previo a JavaScript. */
class MetadatosTiendaOnlineTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaTiendaParaSeo;

    /** Prepara un comercio con precios públicos y bloquea las llamadas a imágenes externas. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->armarComercio();
    }

    /** El título editable de la portada no cambia el nombre visible del comercio. */
    public function test_inicio_usa_el_titulo_seo_y_la_descripcion_configurada()
    {
        $this->configurar(['meta_description' => '<p>Vinos por caja con entregas en Córdoba.</p>']);

        // La migración pertenece al ERP. Simula el atributo leído en una base que ya la recibió.
        $comercio_id = $this->comercio->id;
        OnlineConfiguration::retrieved(function (OnlineConfiguration $config) use ($comercio_id) {
            if ((int) $config->user_id === (int) $comercio_id) {
                $config->home_seo_title = '  Vinoteca Test | Vinos por caja &amp; bebidas en Córdoba  ';
            }
        });

        $pagina = $this->pagina('/');
        $this->assertSame('Vinoteca Test | Vinos por caja & bebidas en Córdoba', $pagina['titulo']);
        $this->assertSame('Vinos por caja con entregas en Córdoba.', $pagina['descripcion']);
        $this->assertStringContainsString('<h1>Vinoteca Test</h1>', $pagina['cuerpo_html']);
    }

    /** La ficha conserva nombre, descripción y estructura del producto al publicar metadatos propios. */
    public function test_ficha_publica_metadatos_de_tienda_online()
    {
        $articulo = $this->articulo('Malbec Selección');
        $this->descripcion($articulo, 'Notas de cata', '<p>Fruta madura.</p>');
        $this->withArticleMetadata($articulo, [
            'online_store_seo_title' => ' <b>Vino Malbec Selección 750ml</b> - Caja x 6 ',
            'online_store_seo_description' => ' <p>Vino Malbec en caja cerrada &amp; entrega en Córdoba.</p> ',
        ]);

        $pagina = $this->articlePage($articulo);
        $this->assertSame('Vino Malbec Selección 750ml - Caja x 6', $pagina['titulo']);
        $this->assertSame('Vino Malbec en caja cerrada & entrega en Córdoba.', $pagina['descripcion']);
        $this->assertStringContainsString('<h1>Malbec Selección</h1>', $pagina['cuerpo_html']);
        $this->assertStringContainsString('<p>Fruta madura.</p>', $pagina['cuerpo_html']);

        $product = $this->jsonLd($pagina, 'Product');
        $this->assertSame('Malbec Selección', $product['name']);
        $this->assertSame('Notas de cata Fruta madura.', $product['description']);
    }

    /** Sin campos propios se mantienen los generados, incluso cuando Tienda Nube tiene metadatos. */
    public function test_ficha_ignora_metadatos_de_tienda_nube_y_campos_nativos_vacios()
    {
        $articulo = $this->articulo('Malbec Selección');
        $this->descripcion($articulo, 'Notas de cata', '<p>Fruta madura.</p>');
        $this->withArticleMetadata($articulo, [
            'online_store_seo_title' => '   ',
            'online_store_seo_description' => '<p>&nbsp;</p>',
            'seo_title' => 'Producto de Tienda Nube',
            'seo_description' => 'Descripción de Tienda Nube',
        ]);

        $pagina = $this->articlePage($articulo);
        $this->assertSame('Malbec Selección | Vinoteca Test', $pagina['titulo']);
        $this->assertSame('Notas de cata Fruta madura.', $pagina['descripcion']);
    }

    /** Los enlaces de los relacionados permanecen fuera del texto elegible para snippets. */
    public function test_relacionados_conservan_enlaces_fuera_del_fragmento_de_busqueda()
    {
        $category = $this->categoria('Malbec');
        $articulo = $this->articulo('Malbec Principal', ['category_id' => $category->id]);
        $related = $this->articulo('Malbec Relacionado', ['category_id' => $category->id]);
        $related_path = 'https://mitienda.test/articulos/'.$related->slug.'/'.$this->comercio->id;

        $body = $this->articlePage($articulo)['cuerpo_html'];
        $this->assertStringContainsString('<section data-nosnippet><h2>Productos relacionados</h2>', $body);
        $this->assertStringContainsString('<a href="'.$related_path.'">Malbec Relacionado</a>', $body);
    }

    /** El feed y la ficha usan el mismo precio ARS y stock para cada producto. */
    public function test_feed_y_ficha_coinciden_con_lista_publica_recargo_y_stock()
    {
        $this->configurar(['online_price_surchage' => 10, 'show_articles_without_stock' => 1]);

        // Usa la lista pública prioritaria antes de calcular el recargo.
        $lista = new PriceType;
        $lista->name = 'Lista Pública Tienda Online';
        $lista->position = 99999;
        $lista->user_id = $this->comercio->id;
        $lista->save();

        $fixtures = [
            ['Malbec Disponible', 10, 'in_stock', 'InStock'],
            ['Malbec Agotado', 0, 'out_of_stock', 'OutOfStock'],
        ];
        $articulos = [];
        foreach ($fixtures as [$nombre, $stock, $feed_stock, $schema_stock]) {
            $articulo = $this->articulo($nombre, ['stock' => $stock, 'final_price' => 999]);
            $articulo->price_types()->attach($lista->id, ['final_price' => 1000]);
            $this->imagen($articulo, 'https://cdn.test/malbec.jpg');
            $articulos[$articulo->id] = [$articulo, $feed_stock, $schema_stock];
        }

        $response = $this->get('/api/seo/feed-google/'.$this->comercio->id.'?sitio=https%3A%2F%2Fmitienda.test')
            ->assertOk();
        $feed = simplexml_load_string($response->getContent());
        $this->assertNotFalse($feed);

        foreach ($feed->channel->item as $item) {
            $info = $item->children('http://base.google.com/ns/1.0');
            $id = (int) $info->id;
            if (!isset($articulos[$id])) {
                continue;
            }

            [$articulo, $feed_stock, $schema_stock] = $articulos[$id];
            $pagina = $this->articlePage($articulo);
            $offer = $this->jsonLd($pagina, 'Product')['offers'];
            $this->assertSame('1100.00', $offer['price']);
            $this->assertSame('ARS', $offer['priceCurrency']);
            $this->assertSame($offer['price'].' '.$offer['priceCurrency'], (string) $info->price);
            $this->assertSame('https://schema.org/'.$schema_stock, $offer['availability']);
            $this->assertSame($feed_stock, (string) $info->availability);
            $this->assertSame($pagina['canonica'], (string) $item->link);
            unset($articulos[$id]);
        }

        $this->assertSame([], $articulos, 'Ambos artículos deben figurar en el feed.');
    }

    /**
     * Agrega los atributos que leería la tienda con el esquema nuevo, sin alterar el de este fixture.
     *
     * @param Article $articulo
     * @param array $attributes
     */
    private function withArticleMetadata(Article $articulo, array $attributes): void
    {
        $id = (int) $articulo->id;
        Article::retrieved(function (Article $read) use ($id, $attributes) {
            if ((int) $read->id === $id) {
                $read->setRawAttributes(array_merge($read->getAttributes(), $attributes), true);
            }
        });
    }

    /** Lee la respuesta SEO por la ruta canónica del artículo. */
    private function articlePage(Article $articulo): array
    {
        return $this->pagina('/articulos/'.$articulo->slug.'/'.$this->comercio->id);
    }
}
