<?php

namespace Tests\Feature\Autopartes;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * CA5 y CA6 — la ficha del repuesto: «Equivalencias», «Sirve para» y la marca de compatibilidad (E4).
 *
 * `GET /api/articles/autoparts/{article_id}/{commerce_id}` (publica). Escenario de `ArmaAutopartes`:
 *   A = sin_marcar    «5U0 413 031», Gol 2008-2012.
 *   B = habilitado    «5U0413031», sin vehiculos propios (hereda).
 *   C = deshabilitado «5U0-413-031», Palio 2000-2005.
 *   + un articulo offline y uno de otro comercio con el mismo codigo (nunca aparecen).
 *
 * Los equivalentes se hidratan con las MISMAS reglas del catalogo (online, stock, lista del
 * comprador, precio de la lista): una equivalencia no puede mostrar lo que el catalogo esconde.
 */
class ArticleAutopartsTest extends TestCase
{
    use ArmaAutopartes;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->olvidar_las_memorias_de_autopartes();
        $this->armar_autopartes();
    }

    protected function tearDown(): void
    {
        $this->olvidar_las_memorias_de_autopartes();

        parent::tearDown();
    }

    /**
     * La URL de autopartes de un articulo, con el filtro de vehiculo opcional.
     *
     * @param  \App\Article  $article
     * @param  string  $query
     * @return string
     */
    private function url($article, $query = '')
    {
        return "/api/articles/autoparts/{$article->id}/{$this->comercio->id}".($query === '' ? '' : "?$query");
    }

    /**
     * Los equivalentes salen ordenados por id, sin el offline ni el de otro comercio, con marca,
     * stock y el MISMO precio que la ficha del articulo.
     *
     * @return void
     */
    public function test_equivalents_follow_catalog_visibility_and_prices()
    {
        // Visitante: A tiene como equivalentes a B y C (por id).
        $respuesta = $this->getJson($this->url($this->sin_marcar))->assertOk();
        $equivalentes = $respuesta->json('equivalents');

        $this->assertSame([$this->habilitado->id, $this->deshabilitado->id], array_map('intval', array_column($equivalentes, 'id')));
        $ids = array_column($equivalentes, 'id');
        $this->assertNotContains($this->equivalente_offline->id, $ids, 'el articulo online=0 no se ofrece');
        $this->assertNotContains($this->equivalente_ajeno->id, $ids, 'el de otro comercio no se ofrece');
        $this->assertNotContains($this->sin_marcar->id, $ids, 'un articulo no es equivalente de si mismo');

        // El precio de B es el de su ficha, en la misma sesion (1500 para el visitante).
        $b = $equivalentes[0];
        $ficha = $this->getJson("/api/articles/{$this->habilitado->slug}/{$this->comercio->id}")->assertOk()->json('article');
        $this->assertEquals($ficha['final_price'], $b['final_price']);
        $this->assertEquals(1500, $b['final_price']);

        // Cada equivalente trae marca y stock (como un item de articles/similars).
        $this->assertArrayHasKey('stock', $b);
        $this->assertSame('Habilitada', $b['brand']['name']);

        // Sin equivalentes: arreglo vacio, no clave ausente.
        $solo = $this->articulo($this->comercio, ['name' => 'Catalogo Sin Equivalentes']);
        $this->add_code($solo, 'UNICO-1');
        $this->getJson($this->url($solo))->assertOk()->assertJsonPath('equivalents', [])->assertJsonPath('fitments', []);

        // Un equivalente sin stock sale del bloque cuando la tienda no muestra articulos sin stock.
        \App\OnlineConfiguration::where('user_id', $this->comercio->id)->update(['show_articles_without_stock' => 0]);
        \Illuminate\Support\Facades\DB::table('articles')->where('id', $this->deshabilitado->id)->update(['stock' => 0]);
        \App\Http\Controllers\Helpers\ContextoDeComercio::olvidar();

        $sin_c = $this->getJson($this->url($this->sin_marcar))->assertOk()->json('equivalents');
        $this->assertSame([$this->habilitado->id], array_map('intval', array_column($sin_c, 'id')));
    }

    /**
     * «Sirve para»: lo propio sin marca de herencia, y lo heredado de los equivalentes directos con
     * `inherited: true` (sin publicar ids de articulos).
     *
     * @return void
     */
    public function test_fitments_own_and_inherited()
    {
        // A: una fila propia.
        $a = $this->getJson($this->url($this->sin_marcar))->assertOk()->json('fitments');
        $this->assertSame([[
            'brand'       => 'Volkswagen',
            'model'       => 'Gol',
            'version'     => null,
            'year_from'   => 2008,
            'year_to'     => 2012,
            'observation' => null,
            'inherited'   => false,
        ]], $a);

        // B: sin propias, hereda el Gol de A y el Palio de C.
        $b = $this->getJson($this->url($this->habilitado))->assertOk()->json('fitments');
        $this->assertCount(2, $b);
        $por_modelo = [];
        foreach ($b as $fila) {
            $this->assertTrue($fila['inherited'], 'lo de B es heredado');
            $this->assertArrayNotHasKey('inherited_from_article_id', $fila, 'no se publica el id del equivalente');
            $por_modelo[$fila['model']] = $fila;
        }
        ksort($por_modelo);
        $this->assertSame(['Gol', 'Palio'], array_keys($por_modelo));
        $this->assertSame([2008, 2012], [$por_modelo['Gol']['year_from'], $por_modelo['Gol']['year_to']]);
        $this->assertSame('Fiat', $por_modelo['Palio']['brand']);
        $this->assertSame([2000, 2005], [$por_modelo['Palio']['year_from'], $por_modelo['Palio']['year_to']]);

        // C: sus propias.
        $c = $this->getJson($this->url($this->deshabilitado))->assertOk()->json('fitments');
        $this->assertCount(1, $c);
        $this->assertFalse($c[0]['inherited']);
        $this->assertSame('Palio', $c[0]['model']);

        // La version se nombra cuando la compatibilidad la tiene.
        $this->add_fitment($this->deshabilitado, $this->gol_id, 2013, 2014, $this->version_16_id, 'Solo motor 1.6');
        $con_version = collect($this->getJson($this->url($this->deshabilitado))->json('fitments'))->firstWhere('model', 'Gol');
        $this->assertSame('1.6 8V', $con_version['version']);
        $this->assertSame('Solo motor 1.6', $con_version['observation']);
    }

    /**
     * Con `equivalences_share_vehicles = 0` lo heredado desaparece, pero las equivalencias siguen.
     *
     * @return void
     */
    public function test_inheritance_off_hides_inherited_fitments()
    {
        $this->set_share_vehicles($this->comercio, false);

        $b = $this->getJson($this->url($this->habilitado))->assertOk();
        $this->assertSame([], $b->json('fitments'));
        $this->assertCount(2, $b->json('equivalents'), 'las equivalencias no dependen de la herencia');

        // Lo propio no cambia.
        $this->assertCount(1, $this->getJson($this->url($this->sin_marcar))->json('fitments'));
    }

    /**
     * Un comprador de la lista Mayorista (restringida) solo ve equivalentes habilitados para su
     * lista, y el articulo que su lista no habilita responde 404 como su ficha.
     *
     * @return void
     */
    public function test_restricted_list_buyer_sees_only_enabled_equivalents()
    {
        $this->comoComprador($this->compradorConLista($this->comercio, $this->mayorista->id));

        // B esta habilitado para Mayorista; A (sin marcar) y C (deshabilitado) no.
        $this->getJson($this->url($this->habilitado))->assertOk()
            ->assertJsonPath('equivalents', []);

        $this->getJson($this->url($this->sin_marcar))->assertNotFound()
            ->assertJsonPath('message', 'No encontramos el artículo.');
        $this->getJson($this->url($this->deshabilitado))->assertNotFound();

        // El visitante (Minorista, sin restriccion) sigue viendo los tres.
        $this->comoVisitante();
        $this->getJson($this->url($this->sin_marcar))->assertOk();
    }

    /**
     * Articulo ajeno, inexistente o borrado → 404; el comercio de la ruta acota la consulta.
     *
     * @return void
     */
    public function test_unknown_or_foreign_article_is_404()
    {
        // Contraste: el articulo propio y visible SI responde (la ruta existe y la capacidad esta encendida).
        $this->getJson($this->url($this->sin_marcar))->assertOk();

        $this->getJson("/api/articles/autoparts/{$this->equivalente_ajeno->id}/{$this->comercio->id}")->assertNotFound();
        $this->getJson("/api/articles/autoparts/99999999/{$this->comercio->id}")->assertNotFound();
        $this->getJson("/api/articles/autoparts/abc/{$this->comercio->id}")->assertNotFound();
    }

    /**
     * CA6 — `vehicle_match` del articulo y de cada equivalente segun el vehiculo elegido.
     *
     * Gol 2010: A true, B true (hereda), C false. Palio 2003: A false, B true, C true. Sin filtro o
     * con un filtro invalido: null en todos.
     *
     * @return void
     */
    public function test_vehicle_match_for_article_and_equivalents()
    {
        $gol = "vehicle_model_id={$this->gol_id}&vehicle_year=2010";
        $palio = "vehicle_model_id={$this->palio_id}&vehicle_year=2003";

        // Pidiendo A con Gol 2010: A true; equivalentes B true y C false.
        $r = $this->getJson($this->url($this->sin_marcar, $gol))->assertOk();
        $this->assertTrue($r->json('vehicle_match'));
        $this->assertSame(
            [$this->habilitado->id => true, $this->deshabilitado->id => false],
            $this->match_por_id($r->json('equivalents'))
        );

        // Pidiendo C con Gol 2010: C false; equivalentes A y B true.
        $r = $this->getJson($this->url($this->deshabilitado, $gol))->assertOk();
        $this->assertFalse($r->json('vehicle_match'));
        $this->assertSame(
            [$this->habilitado->id => true, $this->sin_marcar->id => true],
            $this->match_por_id($r->json('equivalents'))
        );

        // Palio 2003: A false, B true, C true.
        $r = $this->getJson($this->url($this->sin_marcar, $palio))->assertOk();
        $this->assertFalse($r->json('vehicle_match'));
        $this->assertSame(
            [$this->habilitado->id => true, $this->deshabilitado->id => true],
            $this->match_por_id($r->json('equivalents'))
        );

        // Pidiendo B (hereda): con Gol 2010 es true.
        $this->assertTrue($this->getJson($this->url($this->habilitado, $gol))->json('vehicle_match'));

        // Con herencia apagada, B ya no «sirve» para el Gol.
        $this->set_share_vehicles($this->comercio, false);
        $this->assertFalse($this->getJson($this->url($this->habilitado, $gol))->json('vehicle_match'));
        $this->set_share_vehicles($this->comercio, true);

        // Sin filtro, o con una seleccion invalida (año imposible, modelo de otro comercio): null.
        $otro = $this->comercioConTienda();
        $modelo_ajeno = $this->make_model($otro, $this->make_brand($otro, 'Ford'), 'Focus');
        foreach (['', 'vehicle_model_id='.$this->gol_id, "vehicle_model_id=$modelo_ajeno&vehicle_year=2010", "vehicle_model_id={$this->gol_id}&vehicle_year=1500"] as $filtro) {
            $r = $this->getJson($this->url($this->sin_marcar, $filtro))->assertOk();
            $this->assertNull($r->json('vehicle_match'), "filtro [$filtro]");
            foreach ($r->json('equivalents') as $equivalente) {
                $this->assertArrayHasKey('vehicle_match', $equivalente);
                $this->assertNull($equivalente['vehicle_match'], "filtro [$filtro]");
            }
        }

        // La version se respeta: A sirve para todas las versiones, asi que con 1.4 sigue true.
        $this->assertTrue($this->getJson($this->url($this->sin_marcar, "$gol&vehicle_version_id={$this->version_14_id}"))->json('vehicle_match'));
        // Un articulo solo para la 1.6 8V no sirve para la 1.4.
        $solo_16 = $this->articulo($this->comercio, ['name' => 'Catalogo Solo 1.6']);
        $this->add_fitment($solo_16, $this->gol_id, 2008, 2012, $this->version_16_id);
        $this->assertTrue($this->getJson($this->url($solo_16, "$gol&vehicle_version_id={$this->version_16_id}"))->json('vehicle_match'));
        $this->assertFalse($this->getJson($this->url($solo_16, "$gol&vehicle_version_id={$this->version_14_id}"))->json('vehicle_match'));
    }

    /**
     * Mapa `id => vehicle_match` de la lista de equivalentes.
     *
     * @param  array  $equivalentes
     * @return array
     */
    private function match_por_id(array $equivalentes)
    {
        $mapa = [];

        foreach ($equivalentes as $equivalente) {
            $mapa[(int) $equivalente['id']] = $equivalente['vehicle_match'];
        }

        return $mapa;
    }
}
