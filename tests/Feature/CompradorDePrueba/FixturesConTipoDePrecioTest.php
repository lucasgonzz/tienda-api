<?php

namespace Tests\Feature\CompradorDePrueba;

use App\OnlineConfiguration;
use App\OnlinePriceType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Seguimiento de la misión tiendas-comprador-prueba (9/12/2026): las fixtures locales tienen que dejar
 * cada comercio con un tipo de precio válido en su configuración online.
 *
 * Defecto que fija: `comprador-prueba:fixtures-locales` creaba la `OnlineConfiguration` sin
 * `online_price_type_id` (con `register_to_buy` en 1 por defecto) y la SPA real rompía en
 * `puede_ver_precios` (TypeError al leer `.slug` de un tipo nulo): la ficha salía sin precio ni botones.
 *
 * No modifica ni reemplaza los tests de aceptación existentes: sólo agrega esta comprobación.
 */
class FixturesConTipoDePrecioTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Corre el comando y devuelve los ids de comercio creados.
     *
     * @return int[]
     */
    private function correrFixtures()
    {
        $codigo = Artisan::call('comprador-prueba:fixtures-locales');
        $salida = Artisan::output();

        $this->assertSame(0, $codigo, 'Las fixtures salen con código 0 en testing. Salida: '.$salida);

        $json = json_decode($salida, true);
        $this->assertIsArray($json, 'La salida es un JSON: '.$salida);
        $this->assertCount(2, $json['comercios'], 'Crea dos comercios.');

        return array_column($json['comercios'], 'id');
    }

    /**
     * Verifica que cada comercio tiene tipo de precio no nulo y apuntando a una fila existente.
     *
     * @param  int[]  $comercio_ids
     * @return void
     */
    private function afirmarTipoDePrecioValido(array $comercio_ids)
    {
        foreach ($comercio_ids as $comercio_id) {
            $configuracion = OnlineConfiguration::where('user_id', $comercio_id)->first();
            $this->assertNotNull($configuracion, 'El comercio '.$comercio_id.' tiene configuración online.');
            $this->assertNotNull($configuracion->online_price_type_id, 'El comercio '.$comercio_id.' tiene online_price_type_id no nulo.');
            $this->assertTrue(
                OnlinePriceType::where('id', $configuracion->online_price_type_id)->exists(),
                'El online_price_type_id del comercio '.$comercio_id.' apunta a un tipo existente.'
            );
        }
    }

    /**
     * Con el catálogo de tipos de precio ya sembrado se reutiliza (no se duplica).
     */
    public function test_cada_comercio_de_las_fixtures_tiene_tipo_de_precio_valido()
    {
        $slug_all = OnlinePriceType::where('slug', 'all')->exists();
        $cantidad_antes = OnlinePriceType::count();

        $ids = $this->correrFixtures();

        $this->afirmarTipoDePrecioValido($ids);
        if ($slug_all) {
            $this->assertSame($cantidad_antes, OnlinePriceType::count(), 'Si el tipo «all» existe se reutiliza, no se crea otro.');
        }
    }

    /**
     * Con el catálogo vacío (base de prueba sin sembrar) el tipo «all» se crea.
     */
    public function test_si_el_catalogo_esta_vacio_se_crea_el_tipo_all()
    {
        // Dentro de la transacción del test: el rollback devuelve el catálogo como estaba.
        DB::table('online_price_types')->delete();

        $ids = $this->correrFixtures();

        $this->afirmarTipoDePrecioValido($ids);
        $this->assertSame(1, OnlinePriceType::where('slug', 'all')->count(), 'Se creó exactamente un tipo «all».');
    }
}
