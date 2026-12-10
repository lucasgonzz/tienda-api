<?php

namespace Tests\Feature\Autopartes;

use App\Article;
use App\Http\Controllers\Helpers\VehicleFitmentHelper;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * CA10 (contrato) — las reglas de la tienda dan los mismos resultados que empresa-api.
 *
 * Es la tabla de `VehicleFitmentRulesTest` de empresa-api (origin/develop@cb82e7378, mision 15)
 * replicada contra el `VehicleFitmentHelper` de la tienda, con los mismos nombres y valores
 * esperados:
 *   - R1: coincidencia por modelo, año (extremos inclusivos) y version (0 = todas).
 *   - R3: herencia por equivalencias, un solo nivel, encendida o apagada.
 *   - R4: «sirve para», con lo heredado marcado y deduplicado.
 *
 * Si empresa cambia su tabla de verdad, este archivo se actualiza junto con el helper de la tienda.
 */
class VehicleFitmentParityTest extends TestCase
{
    use ArmaAutopartes;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->olvidar_las_memorias_de_autopartes();

        $this->comercio = $this->comercioConTienda();
        $this->armar_catalogo_de_vehiculos($this->comercio);
    }

    protected function tearDown(): void
    {
        $this->olvidar_las_memorias_de_autopartes();

        parent::tearDown();
    }

    /**
     * P1: Gol 2008-2012 version 1.6 8V; P2: Gol 2008-2012 todas; P3: Gol 2013-2015 todas.
     * Año 2010: con 1.6 8V → [P1, P2]; con 1.4 → [P2]; sin version → [P1, P2]. Año 2014 → [P3].
     *
     * @return void
     */
    public function test_r1_version_matching()
    {
        [$p1, $p2, $p3] = $this->tres_articulos_de_gol();
        $owner = $this->comercio->id;

        $this->assertSame(0, VehicleFitmentHelper::VERSION_ALL);

        $this->assertSame([$p1->id, $p2->id], $this->fit_ids($owner, $this->gol_id, 2010, $this->version_16_id));
        $this->assertSame([$p2->id], $this->fit_ids($owner, $this->gol_id, 2010, $this->version_14_id));
        $this->assertSame([$p1->id, $p2->id], $this->fit_ids($owner, $this->gol_id, 2010, null));
        $this->assertSame([$p1->id, $p2->id], $this->fit_ids($owner, $this->gol_id, 2010));
        $this->assertSame([$p3->id], $this->fit_ids($owner, $this->gol_id, 2014, null));
        $this->assertSame([$p3->id], $this->fit_ids($owner, $this->gol_id, 2014, $this->version_14_id));

        // La consulta R1 en si devuelve las filas propias que coinciden (una por compatibilidad).
        $rows = VehicleFitmentHelper::fitments_query($owner, $this->gol_id, 2010, $this->version_14_id)->get();
        $ids = array_map('intval', $rows->pluck('article_id')->all());
        sort($ids);
        $this->assertSame([$p2->id], $ids);

        // El mismo criterio aplicado sobre un Builder de articulos del comercio.
        $applied = VehicleFitmentHelper::apply_to_articles(
            Article::query()->where('articles.user_id', $owner),
            $owner,
            $this->gol_id,
            2010,
            $this->version_16_id
        )->orderBy('articles.id')->pluck('articles.id')->all();
        $this->assertSame([$p1->id, $p2->id], array_map('intval', $applied));
    }

    /**
     * Los años desde y hasta son inclusivos; un año fuera del rango no coincide; el modelo de otro
     * comercio no devuelve nada.
     *
     * @return void
     */
    public function test_r1_year_bounds_and_owner()
    {
        [$p1, $p2, $p3] = $this->tres_articulos_de_gol();
        $owner = $this->comercio->id;

        $this->assertSame([], $this->fit_ids($owner, $this->gol_id, 2007));
        $this->assertSame([$p1->id, $p2->id], $this->fit_ids($owner, $this->gol_id, 2008));
        $this->assertSame([$p1->id, $p2->id], $this->fit_ids($owner, $this->gol_id, 2012));
        $this->assertSame([$p3->id], $this->fit_ids($owner, $this->gol_id, 2013));
        $this->assertSame([$p3->id], $this->fit_ids($owner, $this->gol_id, 2015));
        $this->assertSame([], $this->fit_ids($owner, $this->gol_id, 2016));
        // La version 1.6 8V no deja pasar al P1 fuera de su rango de años.
        $this->assertSame([$p3->id], $this->fit_ids($owner, $this->gol_id, 2013, $this->version_16_id));

        // Un modelo ajeno al comercio no devuelve nada.
        $other_shop = $this->comercioConTienda();
        $other_brand = $this->make_brand($other_shop, 'Marca de otro comercio');
        $other_model = $this->make_model($other_shop, $other_brand, 'Gol');
        $this->assertSame([], $this->fit_ids($owner, $other_model, 2010));
    }

    /**
     * Escenario R3: A «5U0 413 031» con Gol; B «5U0413031» + «Z9» sin vehiculos; C «5U0413031» con
     * Palio; D «Z9» sin vehiculos. Gol 2010: herencia encendida → [A, B]; apagada → [A]. Palio 2003
     * → [B, C]. D nunca aparece (un solo nivel).
     *
     * @return void
     */
    public function test_r3_inheritance_on_off_and_one_level()
    {
        [$a, $b, $c, $d] = $this->escenario_de_herencia();
        $owner = $this->comercio->id;

        $this->set_share_vehicles($this->comercio, true);
        $this->assertTrue(VehicleFitmentHelper::shares_vehicles_by_equivalence($owner));
        $this->assertSame([$a->id, $b->id], $this->fit_ids($owner, $this->gol_id, 2010));

        $this->set_share_vehicles($this->comercio, false);
        $this->assertFalse(VehicleFitmentHelper::shares_vehicles_by_equivalence($owner));
        $this->assertSame([$a->id], $this->fit_ids($owner, $this->gol_id, 2010));

        // El parametro explicito pisa la configuracion del comercio.
        $this->assertSame([$a->id, $b->id], $this->fit_ids($owner, $this->gol_id, 2010, null, true));
        $this->set_share_vehicles($this->comercio, true);
        $this->assertSame([$a->id], $this->fit_ids($owner, $this->gol_id, 2010, null, false));

        // Con propias valen solo las propias, y lo heredado no se vuelve a heredar.
        $gol_ids = $this->fit_ids($owner, $this->gol_id, 2010);
        $this->assertNotContains($c->id, $gol_ids, 'C tiene propias (Palio): no hereda el Gol de A.');
        $this->assertNotContains($d->id, $gol_ids, 'D es equivalente solo de B, que no tiene propias: un solo nivel.');

        $palio_ids = $this->fit_ids($owner, $this->palio_id, 2003);
        $this->assertSame([$b->id, $c->id], $palio_ids);
        $this->assertNotContains($d->id, $palio_ids);
    }

    /**
     * R4 «sirve para»: propias o, si no hay y la herencia esta encendida, las de los equivalentes
     * directos marcadas con de donde vienen; dos equivalentes con el mismo vehiculo aparecen una vez.
     *
     * @return void
     */
    public function test_r4_marks_inherited_and_deduplicates()
    {
        [$a, $b, $c, $d] = $this->escenario_de_herencia();
        $owner = $this->comercio->id;
        $this->set_share_vehicles($this->comercio, true);

        $own = VehicleFitmentHelper::article_fitments($owner, $a->id);
        $this->assertCount(1, $own);
        $this->assertSame(
            ['brand' => 'Volkswagen', 'model' => 'Gol', 'version' => null, 'year_from' => 2008, 'year_to' => 2012, 'observation' => null, 'inherited_from_article_id' => null],
            $this->normalize_fitment($own[0])
        );

        $inherited = VehicleFitmentHelper::article_fitments($owner, $b->id);
        $by_model = [];
        foreach ($inherited as $fitment) {
            $by_model[$fitment['model']] = $this->normalize_fitment($fitment);
        }
        ksort($by_model);
        $this->assertSame(['Gol', 'Palio'], array_keys($by_model));
        $this->assertSame($a->id, $by_model['Gol']['inherited_from_article_id']);
        $this->assertSame(2008, $by_model['Gol']['year_from']);
        $this->assertSame(2012, $by_model['Gol']['year_to']);
        $this->assertSame($c->id, $by_model['Palio']['inherited_from_article_id']);
        $this->assertSame('Fiat', $by_model['Palio']['brand']);

        // C tiene propias: solo las suyas. D es equivalente de B, que no tiene propias: nada.
        $c_fitments = VehicleFitmentHelper::article_fitments($owner, $c->id);
        $this->assertCount(1, $c_fitments);
        $this->assertNull($c_fitments[0]['inherited_from_article_id']);
        $this->assertSame([], VehicleFitmentHelper::article_fitments($owner, $d->id));

        // Con la herencia apagada, B no hereda y A conserva lo suyo.
        $this->set_share_vehicles($this->comercio, false);
        $this->assertSame([], VehicleFitmentHelper::article_fitments($owner, $b->id));
        $this->assertCount(1, VehicleFitmentHelper::article_fitments($owner, $a->id));

        // Dos equivalentes con el mismo vehiculo (modelo, version y años) aparecen una sola vez y la
        // version viene con su nombre.
        $this->set_share_vehicles($this->comercio, true);
        $target = $this->articulo($this->comercio, ['name' => 'Heredero sin vehiculos']);
        $first = $this->articulo($this->comercio, ['name' => 'Equivalente uno']);
        $second = $this->articulo($this->comercio, ['name' => 'Equivalente dos']);
        foreach ([$target, $first, $second] as $article) {
            $this->add_code($article, 'DUP-77');
        }
        $this->add_fitment($first, $this->gol_id, 2008, 2012, $this->version_16_id, 'Motor 1.6');
        $this->add_fitment($second, $this->gol_id, 2008, 2012, $this->version_16_id, 'Motor 1.6');

        $fitments = VehicleFitmentHelper::article_fitments($owner, $target->id);
        $this->assertCount(1, $fitments, 'Dos equivalentes con el mismo vehiculo se muestran una sola vez.');
        $this->assertSame('1.6 8V', $fitments[0]['version']);
        $this->assertContains((int) $fitments[0]['inherited_from_article_id'], [$first->id, $second->id]);
    }

    /**
     * Los tres articulos de CA2: P1 sola 1.6 8V; P2 todas; P3 Gol 2013-2015.
     *
     * @return array
     */
    private function tres_articulos_de_gol()
    {
        $p1 = $this->articulo($this->comercio, ['name' => 'P1 solo 1.6 8V']);
        $p2 = $this->articulo($this->comercio, ['name' => 'P2 todas las versiones']);
        $p3 = $this->articulo($this->comercio, ['name' => 'P3 Gol 2013 a 2015']);
        $this->add_fitment($p1, $this->gol_id, 2008, 2012, $this->version_16_id);
        $this->add_fitment($p2, $this->gol_id, 2008, 2012, VehicleFitmentHelper::VERSION_ALL);
        $this->add_fitment($p3, $this->gol_id, 2013, 2015);

        return [$p1, $p2, $p3];
    }

    /**
     * Escenario de herencia: A con Gol y «5U0 413 031»; B «5U0413031» + «Z9» sin vehiculos; C
     * «5U0413031» con Palio; D «Z9» sin vehiculos.
     *
     * @return array [A, B, C, D]
     */
    private function escenario_de_herencia()
    {
        $a = $this->articulo($this->comercio, ['name' => 'A 5U0 con Gol']);
        $b = $this->articulo($this->comercio, ['name' => 'B 5U0 sin vehiculos']);
        $c = $this->articulo($this->comercio, ['name' => 'C 5U0 con Palio']);
        $d = $this->articulo($this->comercio, ['name' => 'D solo por Z9']);
        $this->add_code($a, '5U0 413 031');
        $this->add_code($b, '5U0413031');
        $this->add_code($b, 'Z9');
        $this->add_code($c, '5U0413031');
        $this->add_code($d, 'Z9');
        $this->add_fitment($a, $this->gol_id, 2008, 2012);
        $this->add_fitment($c, $this->palio_id, 2000, 2005);

        return [$a, $b, $c, $d];
    }

    /**
     * Ids de articulos que coinciden con el vehiculo, como enteros.
     *
     * @param  mixed  ...$arguments  Los de `VehicleFitmentHelper::article_ids`.
     * @return array
     */
    private function fit_ids(...$arguments)
    {
        return array_map('intval', VehicleFitmentHelper::article_ids(...$arguments));
    }

    /**
     * Deja la fila de «sirve para» con tipos comparables.
     *
     * @param  array  $fitment
     * @return array
     */
    private function normalize_fitment(array $fitment)
    {
        return [
            'brand'                     => $fitment['brand'],
            'model'                     => $fitment['model'],
            'version'                   => $fitment['version'],
            'year_from'                 => (int) $fitment['year_from'],
            'year_to'                   => (int) $fitment['year_to'],
            'observation'               => $fitment['observation'],
            'inherited_from_article_id' => $fitment['inherited_from_article_id'] === null ? null : (int) $fitment['inherited_from_article_id'],
        ];
    }
}
