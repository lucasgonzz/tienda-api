<?php

namespace Tests\Feature\DescripcionPorCanal;

use App\Article;
use App\Description;
use App\PromocionVinoteca;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\CatalogoPorLista\ArmaCatalogoPorLista;
use Tests\TestCase;

/**
 * La descripción de la ficha pública por canal (misión descripcion-articulo-por-canal, 10/12/2026).
 *
 * Contexto (PLAN §2): empresa-api agrega a `articles` el HTML de Categoría (`general_description`), el de Tienda online
 * (`online_store_description`), de dónde salió el de Categoría (`general_description_source`: null legado, `rows`
 * proyección de las filas unificadas, `manual` edición en el formulario), un respaldo interno del texto anterior
 * (`general_description_backup`) y el HTML de Mercado Libre (`meli_description_html`). La tabla `descriptions` NO se
 * borra: queda como estaba y sigue viajando en la ficha (contrato con la tienda-spa vieja).
 *
 * Contrato que clavan estos tests sobre `GET /api/articles/{segmento}/{comercio}` (clave nueva `article.description_html`):
 *   - `online_store_description` con contenido (texto o imagen) gana siempre, cualquiera sea la fuente.
 *   - Si no, con fuente `manual`: `general_description` (string; vacío si la edición manual dejó Categoría en blanco,
 *     para que la tienda nueva NO resucite las filas viejas).
 *   - Si no (fuente `rows` o legado): `description_html` sin valor útil (null o ausente) y la tienda pinta las filas
 *     de `descriptions` como hoy: la proyección `rows` es equivalente a esas filas y así la vista queda exacta.
 *   - `descriptions` sigue en la respuesta, con títulos y contenidos literales y en orden de id.
 *   - Nunca salen al público `meli_description_html` ni `general_description_backup`.
 *   - Despliegue mixto: con una base cuyo esquema todavía no tiene las columnas (empresa-api viejo), la ficha responde
 *     igual que hoy.
 *   - Las promociones de vinoteca conservan su ficha y su campo `description`.
 *
 * Por qué hace falta código en tienda-api (no alcanza con la serialización de Eloquent): `Article::toArray()` ya
 * publicaría solas las columnas nuevas (la consulta es `select *` y `$guarded = []`), pero (1) publicaría también el
 * HTML de Mercado Libre y el respaldo, que el PLAN dice que no son públicos, y (2) la regla de precedencia (canal propio
 * → Categoría manual → filas) no la puede resolver la SPA sola con la fuente `rows` sin duplicar la lógica de "HTML
 * vacío" en cada consumidor (ficha, resumen y SEO). La clave derivada la resuelve una vez la API.
 *
 * Esquema: tienda-api no tiene migraciones y las columnas las crea empresa-api. Este test NO corre DDL ni muta tablas
 * globales (un `ALTER TABLE` desde otra conexión se bloquea contra el bloqueo de metadatos de la transacción del caso).
 * Para simular el esquema nuevo sobre la API real, un evento Eloquent `Article::retrieved` acotado al id del artículo
 * creado por el caso suma los atributos crudos opcionales al modelo recién leído, sin tocar la base. El evento vive en
 * el dispatcher de la aplicación, que `TestCase` renueva en cada caso: no se filtra a otros tests. Sin esa inyección el
 * artículo llega como desde un esquema viejo. Datos ficticios, comercio propio por caso y todo se deshace con
 * DatabaseTransactions.
 */
class FichaDescripcionPorCanalTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaCatalogoPorLista;

    /** Columnas que no pueden salir nunca en la ficha pública. */
    const COLUMNAS_PRIVADAS = ['meli_description_html', 'general_description_backup'];

    /** El comercio del caso. */
    protected $comercio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->olvidarLasMemorias();
        $this->comercio = $this->comercioConTienda();
        $this->comoVisitante();
    }

    protected function tearDown(): void
    {
        $this->olvidarLasMemorias();

        parent::tearDown();
    }

    /**
     * Un artículo del comercio que, al leerse, trae los atributos nuevos indicados (como los dejaría empresa-api). La
     * inyección es sólo en memoria y sólo para el id de este artículo; con `[]` no se inyecta nada (esquema viejo).
     *
     * @param  array  $atributos_nuevos  Atributo => valor crudo (columnas que la base de testing puede no tener).
     * @param  array  $columnas_reales  Columnas reales de `articles` a escribir en la fila (p. ej. `slug`).
     * @return \App\Article
     */
    private function articulo_con(array $atributos_nuevos, array $columnas_reales = [])
    {
        $articulo = $this->articulo($this->comercio, ['name' => 'ZZ Articulo Descripcion Por Canal']);

        if ($columnas_reales !== []) {
            DB::table('articles')->where('id', $articulo->id)->update($columnas_reales);
        }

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

    /**
     * Las filas legadas de `descriptions` del artículo, en el orden en que se insertan (id creciente).
     *
     * @param  \App\Article  $articulo
     * @param  array  $filas  Lista de [título, contenido].
     * @return array  Lista de ['title' => ..., 'content' => ...] esperada en la respuesta.
     */
    private function filas_legadas(Article $articulo, array $filas)
    {
        $esperadas = [];

        foreach ($filas as $fila) {
            DB::table('descriptions')->insert([
                'title'      => $fila[0],
                'content'    => $fila[1],
                'article_id' => $articulo->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $esperadas[] = ['title' => $fila[0], 'content' => $fila[1]];
        }

        return $esperadas;
    }

    /**
     * La ficha por slug.
     *
     * @param  \App\Article  $articulo
     * @return \Illuminate\Testing\TestResponse
     */
    private function ficha(Article $articulo)
    {
        return $this->json('GET', '/api/articles/'.$articulo->slug.'/'.$this->comercio->id)->assertStatus(200);
    }

    /**
     * Título y contenido de cada fila de `descriptions` de la respuesta, en el orden recibido.
     *
     * @param  \Illuminate\Testing\TestResponse  $respuesta
     * @return array
     */
    private function filas_de_la_respuesta($respuesta)
    {
        $filas = [];

        foreach ((array) $respuesta->json('article.descriptions') as $fila) {
            $filas[] = ['title' => $fila['title'], 'content' => $fila['content']];
        }

        return $filas;
    }

    /** Filas típicas de una ficha legada: texto plano con saltos, HTML del ERP y un título con caracteres especiales. */
    private function filas_de_ejemplo()
    {
        return [
            ['Medidas', "Alto: 30 cm\nAncho: 20 cm"],
            ['Materiales <acero> & más', '<p>Acero <strong>inoxidable</strong><br />apto lavavajillas</p>'],
            ['Garantía', '6 meses'],
        ];
    }

    /** El canal propio de la tienda gana aunque la fuente de Categoría sea la proyección de filas. */
    public function test_tienda_online_propia_es_la_descripcion_publica_con_fuente_rows()
    {
        $articulo = $this->articulo_con([
            'general_description'        => '<div class="cc-description-section"><p class="title">Medidas</p></div>',
            'general_description_source' => 'rows',
            'online_store_description'   => '<h2>Para tu cocina</h2><p>Texto <em>propio</em> de la tienda</p>',
        ]);
        $esperadas = $this->filas_legadas($articulo, $this->filas_de_ejemplo());

        $respuesta = $this->ficha($articulo);

        $this->assertSame('<h2>Para tu cocina</h2><p>Texto <em>propio</em> de la tienda</p>', $respuesta->json('article.description_html'));
        $this->assertSame($esperadas, $this->filas_de_la_respuesta($respuesta), 'La relación legada sigue viajando.');
    }

    /** El canal propio gana también sobre una Categoría manual. */
    public function test_tienda_online_propia_gana_sobre_categoria_manual()
    {
        $articulo = $this->articulo_con([
            'general_description'        => '<p>Texto de <strong>Categoría</strong></p>',
            'general_description_source' => 'manual',
            'online_store_description'   => '<p>Texto de la tienda</p>',
        ]);

        $this->assertSame('<p>Texto de la tienda</p>', $this->ficha($articulo)->json('article.description_html'));
    }

    /** Un canal propio con sólo una imagen tiene contenido: no recurre a Categoría. */
    public function test_tienda_online_con_solo_una_imagen_tiene_contenido()
    {
        $imagen = '<p><img src="https://cdn.example.test/ficha.jpg" alt="Ficha"></p>';
        $articulo = $this->articulo_con([
            'general_description'        => '<p>Texto de Categoría</p>',
            'general_description_source' => 'manual',
            'online_store_description'   => $imagen,
        ]);

        $this->assertSame($imagen, $this->ficha($articulo)->json('article.description_html'));
    }

    /** Categoría manual con Tienda online vacía: la ficha toma Categoría. */
    public function test_categoria_manual_cuando_tienda_online_esta_vacia()
    {
        $articulo = $this->articulo_con([
            'general_description'        => '<h3>Uso</h3><ul><li>Interior</li><li>Exterior</li></ul>',
            'general_description_source' => 'manual',
            'online_store_description'   => null,
        ]);
        $esperadas = $this->filas_legadas($articulo, [['Viejo', 'Texto anterior a la edición manual']]);

        $respuesta = $this->ficha($articulo);

        $this->assertSame('<h3>Uso</h3><ul><li>Interior</li><li>Exterior</li></ul>', $respuesta->json('article.description_html'));
        $this->assertSame($esperadas, $this->filas_de_la_respuesta($respuesta), 'La relación legada sigue viajando para la tienda vieja.');
    }

    /** Un HTML "vacío" del editor (párrafo con salto o espacios) cuenta como vacío y recurre a Categoría manual. */
    public function test_tienda_online_con_html_vacio_del_editor_recurre_a_categoria_manual()
    {
        foreach (['', '   ', '<p><br></p>', '<p>&nbsp;</p>', "<p> </p>\n<p><br/></p>"] as $vacio) {
            $articulo = $this->articulo_con([
                'general_description'        => '<p>Categoría</p>',
                'general_description_source' => 'manual',
                'online_store_description'   => $vacio,
            ]);

            $this->assertSame('<p>Categoría</p>', $this->ficha($articulo)->json('article.description_html'), 'Vacío: '.json_encode($vacio));
        }
    }

    /**
     * Categoría manual en blanco: la clave sigue presente como string vacío (gobierna el campo nuevo), así la tienda
     * nueva no resucita las filas viejas que siguen en la tabla.
     */
    public function test_categoria_manual_en_blanco_no_resucita_las_filas()
    {
        $articulo = $this->articulo_con([
            'general_description'        => null,
            'general_description_source' => 'manual',
            'online_store_description'   => '<p><br></p>',
        ]);
        $this->filas_legadas($articulo, [['Viejo', 'No tiene que volver']]);

        $respuesta = $this->ficha($articulo);

        $this->assertArrayHasKey('description_html', $respuesta->json('article'));
        $this->assertSame('', $respuesta->json('article.description_html'));
    }

    /**
     * Artículo migrado (fuente `rows`) sin canal propio: sin clave útil, y las filas llegan literales y en orden para
     * que la tienda las pinte exactamente como hoy (título como texto, saltos, HTML del contenido).
     */
    public function test_fuente_rows_sin_canal_propio_conserva_la_vista_de_las_filas()
    {
        $articulo = $this->articulo_con([
            'general_description'        => '<div class="cc-description-section"><p class="title">Medidas</p></div>',
            'general_description_source' => 'rows',
            'online_store_description'   => null,
        ]);
        $esperadas = $this->filas_legadas($articulo, $this->filas_de_ejemplo());

        $respuesta = $this->ficha($articulo);

        $this->assertEmpty($respuesta->json('article.description_html'));
        $this->assertSame($esperadas, $this->filas_de_la_respuesta($respuesta));
    }

    /** Legado con el esquema nuevo (fuente null, columnas vacías): sin clave útil y filas como hoy. */
    public function test_legado_con_esquema_nuevo_conserva_las_filas()
    {
        $articulo = $this->articulo_con([
            'general_description'        => null,
            'general_description_source' => null,
            'online_store_description'   => null,
        ]);
        $esperadas = $this->filas_legadas($articulo, $this->filas_de_ejemplo());

        $respuesta = $this->ficha($articulo);

        $this->assertEmpty($respuesta->json('article.description_html'));
        $this->assertSame($esperadas, $this->filas_de_la_respuesta($respuesta));
    }

    /** Con fuente legada, un texto en `general_description` (respaldo no publicado) no reemplaza a las filas. */
    public function test_legado_no_publica_general_description_sin_fuente_manual()
    {
        $articulo = $this->articulo_con([
            'general_description'        => '<p>No publicado</p>',
            'general_description_source' => null,
        ]);
        $esperadas = $this->filas_legadas($articulo, [['Medidas', '10 cm']]);

        $respuesta = $this->ficha($articulo);

        $this->assertEmpty($respuesta->json('article.description_html'));
        $this->assertSame($esperadas, $this->filas_de_la_respuesta($respuesta));
    }

    /** El HTML de Mercado Libre y el respaldo interno no salen en la ficha pública. */
    public function test_no_publica_mercado_libre_ni_el_respaldo()
    {
        $articulo = $this->articulo_con([
            'general_description'        => '<p>Categoría</p>',
            'general_description_source' => 'manual',
            'general_description_backup' => 'Texto anterior oculto por las filas',
            'meli_description_html'      => '<p>Sólo para Mercado Libre</p>',
        ]);

        $respuesta = $this->ficha($articulo);
        $json = json_encode($respuesta->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach (self::COLUMNAS_PRIVADAS as $columna) {
            $this->assertArrayNotHasKey($columna, $respuesta->json('article'), $columna);
        }
        $this->assertStringNotContainsString('Sólo para Mercado Libre', $json);
        $this->assertStringNotContainsString('Texto anterior oculto por las filas', $json);
    }

    /** La ficha por `~<id>` (artículo sin slug) resuelve la misma clave y tampoco publica lo privado. */
    public function test_ficha_por_tilde_id_resuelve_la_misma_clave()
    {
        $articulo = $this->articulo_con([
            'general_description'        => '<p>Categoría sin slug</p>',
            'general_description_source' => 'manual',
            'general_description_backup' => 'Respaldo oculto',
            'meli_description_html'      => '<p>ML oculto</p>',
        ], ['slug' => null]);

        $respuesta = $this->json('GET', '/api/articles/~'.$articulo->id.'/'.$this->comercio->id)->assertStatus(200);

        $this->assertSame($articulo->id, (int) $respuesta->json('article.id'));
        $this->assertSame('<p>Categoría sin slug</p>', $respuesta->json('article.description_html'));
        foreach (self::COLUMNAS_PRIVADAS as $columna) {
            $this->assertArrayNotHasKey($columna, $respuesta->json('article'), $columna);
        }
    }

    /**
     * Despliegue mixto: tienda-api nueva sobre una base cuyo esquema todavía no tiene las columnas (empresa-api viejo).
     * Sin inyectar atributos, la API real responde 200 con las filas como hoy y sin clave útil ni privadas.
     */
    public function test_esquema_viejo_sin_atributos_nuevos_responde_la_ficha_legada()
    {
        $articulo = $this->articulo_con([]);
        $esperadas = $this->filas_legadas($articulo, $this->filas_de_ejemplo());

        $respuesta = $this->ficha($articulo);

        $this->assertSame($articulo->id, (int) $respuesta->json('article.id'));
        $this->assertEmpty($respuesta->json('article.description_html'));
        $this->assertSame($esperadas, $this->filas_de_la_respuesta($respuesta));
        foreach (self::COLUMNAS_PRIVADAS as $columna) {
            $this->assertArrayNotHasKey($columna, $respuesta->json('article'), $columna);
        }
    }

    /**
     * En memoria: un artículo sin ninguno de los atributos nuevos (cargado de un esquema viejo) se serializa como hoy,
     * sin consultar columnas que no existen.
     */
    public function test_en_memoria_sin_atributos_nuevos_responde_como_legado()
    {
        $articulo = (new Article)->setRawAttributes(['id' => 987654321, 'name' => 'ZZ En Memoria', 'user_id' => $this->comercio->id], true);
        $fila = (new Description)->setRawAttributes(['id' => 1, 'title' => 'Medidas', 'content' => "Alto\nAncho", 'article_id' => 987654321], true);
        $articulo->setRelation('descriptions', collect([$fila]));

        $serializado = $articulo->toArray();

        $this->assertEmpty($serializado['description_html'] ?? null);
        $this->assertSame('Medidas', $serializado['descriptions'][0]['title']);
        $this->assertSame("Alto\nAncho", $serializado['descriptions'][0]['content']);
    }

    /** En memoria: con los atributos nuevos cargados, la misma precedencia y los privados ocultos. */
    public function test_en_memoria_con_atributos_nuevos_resuelve_la_precedencia()
    {
        $base = ['id' => 987654322, 'name' => 'ZZ En Memoria', 'user_id' => $this->comercio->id,
            'general_description_backup' => 'Respaldo', 'meli_description_html' => '<p>ML</p>'];

        $manual = (new Article)->setRawAttributes($base + ['general_description' => '<p>Cat</p>',
            'general_description_source' => 'manual', 'online_store_description' => null], true);
        $propia = (new Article)->setRawAttributes($base + ['general_description' => '<p>Cat</p>',
            'general_description_source' => 'rows', 'online_store_description' => '<p>Tienda</p>'], true);
        $rows = (new Article)->setRawAttributes($base + ['general_description' => '<p>Cat</p>',
            'general_description_source' => 'rows', 'online_store_description' => '<p><br></p>'], true);

        $this->assertSame('<p>Cat</p>', $manual->toArray()['description_html']);
        $this->assertSame('<p>Tienda</p>', $propia->toArray()['description_html']);
        $this->assertEmpty($rows->toArray()['description_html'] ?? null);

        foreach ([$manual, $propia, $rows] as $articulo) {
            foreach (self::COLUMNAS_PRIVADAS as $columna) {
                $this->assertArrayNotHasKey($columna, $articulo->toArray(), $columna);
            }
        }
    }

    /** Las promociones de vinoteca conservan su ficha y su campo `description`. */
    public function test_la_promo_conserva_su_descripcion()
    {
        $promo = PromocionVinoteca::create([
            'name' => 'ZZ Promo Descripcion', 'slug' => 'zz-promo-desc-'.uniqid(), 'user_id' => $this->comercio->id,
            'online' => 1, 'final_price' => 3000, 'stock' => 3, 'description' => "Tres botellas.\nEnvío gratis.",
        ]);

        $respuesta = $this->json('GET', '/api/articles/'.$promo->slug.'/'.$this->comercio->id)->assertStatus(200);

        $this->assertSame($promo->id, (int) $respuesta->json('article.id'));
        $this->assertSame("Tres botellas.\nEnvío gratis.", $respuesta->json('article.description'));
    }
}
