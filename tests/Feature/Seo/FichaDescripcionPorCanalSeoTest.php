<?php

namespace Tests\Feature\Seo;

use App\Article;
use App\Http\Controllers\Helpers\DescripcionPorCanalHelper;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * La descripción por canal en /api/seo/pagina (misión descripcion-articulo-por-canal, 10/12/2026).
 *
 * El backend SEO usa la misma descripción ya resuelta (DescripcionPorCanalHelper::resolver) que la ficha:
 *   - null (fuente rows o legado): camino de siempre, filas de `descriptions` y respaldo `articles.descripcion`.
 *   - HTML de Tienda online o Categoría manual: es el texto de la descripción, del JSON-LD y del cuerpo.
 *   - Categoría manual en blanco (''): descripción genérica, sin filas ni `descripcion` antigua.
 *
 * Las columnas nuevas las crea empresa-api y esta base puede no tenerlas: se inyectan en memoria con
 * `Article::retrieved`, acotado al id del artículo del caso (igual que FichaDescripcionPorCanalTest).
 */
class FichaDescripcionPorCanalSeoTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaTiendaParaSeo;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->armarComercio();
    }

    /** Artículo con filas legadas y `descripcion` antigua, más los atributos nuevos que se inyecten al leerlo. */
    private function articuloCon(array $atributos_nuevos)
    {
        $articulo = $this->articulo('Malbec Canal', ['descripcion' => 'Texto antiguo del ERP']);
        $this->descripcion($articulo, 'Notas de cata', '<p>Fila legada</p>');

        if ($atributos_nuevos !== []) {
            $id = $articulo->id;
            Article::retrieved(function (Article $leido) use ($id, $atributos_nuevos) {
                if ((int) $leido->getKey() === $id) {
                    $leido->setRawAttributes(array_merge($leido->getAttributes(), $atributos_nuevos), true);
                }
            });
        }

        return $articulo;
    }

    private function paginaDe($articulo)
    {
        return $this->pagina('/articulos/'.$articulo->slug.'/'.$this->comercio->id);
    }

    private function cuerpo(array $pagina)
    {
        return $pagina['cuerpo_html'];
    }

    public function test_sin_valor_resuelto_conserva_filas_y_markup()
    {
        $pagina = $this->paginaDe($this->articuloCon(['general_description_source' => 'rows', 'general_description' => '<p>De las filas</p>']));

        $this->assertSame('Notas de cata Fila legada', $pagina['descripcion']);
        $this->assertSame('Notas de cata Fila legada', $this->jsonLd($pagina, 'Product')['description']);
        $this->assertStringContainsString('<section><h2>Descripción</h2><p>Notas de cata</p><p>Fila legada</p></section>', $this->cuerpo($pagina));
    }

    public function test_esquema_viejo_sin_columnas_nuevas_queda_igual()
    {
        $pagina = $this->paginaDe($this->articuloCon([]));

        $this->assertSame('Notas de cata Fila legada', $pagina['descripcion']);
        $this->assertStringContainsString('<p>Fila legada</p>', $this->cuerpo($pagina));
    }

    public function test_html_de_tienda_online_gobierna_descripcion_json_ld_y_cuerpo()
    {
        $pagina = $this->paginaDe($this->articuloCon([
            'general_description_source' => 'manual',
            'general_description'        => '<p>De categoría</p>',
            'online_store_description'   => '<p>Solo para <b>la tienda</b></p><p>Segundo</p>',
        ]));

        $this->assertSame('Solo para la tienda Segundo', $pagina['descripcion']);
        $this->assertSame('Solo para la tienda Segundo', $this->jsonLd($pagina, 'Product')['description']);
        $this->assertStringContainsString('<section><h2>Descripción</h2><p>Solo para la tienda</p><p>Segundo</p></section>', $this->cuerpo($pagina));
        $this->assertStringNotContainsString('Fila legada', $this->cuerpo($pagina));
        $this->assertStringNotContainsString('De categoría', $this->cuerpo($pagina));
    }

    public function test_categoria_manual_reemplaza_filas_y_descripcion_antigua()
    {
        $pagina = $this->paginaDe($this->articuloCon([
            'general_description_source' => 'manual',
            'general_description'        => '<p>Texto de categoría</p>',
        ]));

        $this->assertSame('Texto de categoría', $pagina['descripcion']);
        $this->assertSame('Texto de categoría', $this->jsonLd($pagina, 'Product')['description']);
        $this->assertStringContainsString('<p>Texto de categoría</p>', $this->cuerpo($pagina));
        $this->assertStringNotContainsString('Fila legada', $this->cuerpo($pagina));
        $this->assertStringNotContainsString('Texto antiguo del ERP', $this->cuerpo($pagina));
    }

    public function test_categoria_manual_vacia_cae_a_generica_sin_filas_ni_descripcion_antigua()
    {
        $pagina = $this->paginaDe($this->articuloCon([
            'general_description_source' => 'manual',
            'general_description'        => '<p><br></p>&nbsp;',
        ]));

        $this->assertStringStartsWith('Malbec Canal', $pagina['descripcion']);
        $this->assertStringNotContainsString('Fila legada', $pagina['descripcion']);
        $this->assertStringNotContainsString('Texto antiguo', $pagina['descripcion']);
        $this->assertSame($pagina['descripcion'], $this->jsonLd($pagina, 'Product')['description']);
        $this->assertStringNotContainsString('<h2>Descripción</h2>', $this->cuerpo($pagina));
        $this->assertStringNotContainsString('Fila legada', $this->cuerpo($pagina));
        $this->assertStringNotContainsString('Texto antiguo', $this->cuerpo($pagina));
    }

    /** Detección de contenido: imágenes de formatos seguros y UTF-8 inválido. */
    public function test_helper_imagenes_seguras_y_utf8_invalido()
    {
        foreach ([
            '<img src="data:image/png;base64,AAAA">',
            '<img src="data:image/gif;base64,AAAA">',
            '<img src="data:image/jpeg;base64,AAAA">',
            '<img src="https://cdn.test/a.png">',
            '<img src="http://cdn.test/a.png">',
            '<img src="/uploads/a.png">',
        ] as $html) {
            $this->assertTrue(DescripcionPorCanalHelper::tiene_contenido($html), $html);
        }

        foreach ([
            '<img src="data:image/svg+xml;base64,AAAA">',
            '<img src="data:text/html;base64,AAAA">',
            '<img src="javascript:alert(1)">',
            '<img src="//evil.test/a.png">',
            '<img src="https://">',
            '<img src="">',
            "<p>\xB1\x31</p>",
        ] as $html) {
            $this->assertFalse(DescripcionPorCanalHelper::tiene_contenido($html), $html);
        }
    }
}
