<?php

namespace Tests\Feature\Home;

use App\Article;
use App\Http\Controllers\Helpers\ConsultaStockHelper;
use App\Http\Controllers\Helpers\HomeHelper;
use App\Http\Controllers\Helpers\ReservaStockWebHelper;
use App\OnlineConfiguration;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\CatalogoPorLista\ArmaCatalogoPorLista;
use Tests\TestCase;

/**
 * Mision tienda-stock-primero (17/12/2026): cuando la tienda muestra los articulos sin stock,
 * los que tienen stock van primero en los listados paginados y en la busqueda; los "a consultar"
 * despues y los agotados al final. El orden elegido queda como criterio secundario.
 *
 * Base: cinco articulos en la categoria "Ordenable":
 *   A stock 0 (01/01, $100) · B stock 5 (02/01, $300) · C stock null (03/01, $200)
 *   D stock -2 (04/01, $50) · E stock 3 (05/01, $400)
 */
class StockPrimeroTest extends TestCase
{
    use DatabaseTransactions, ArmaCatalogoPorLista;

    /** @var \App\Category  Categoria de los articulos del caso. */
    private $ordenable;

    /** @var int  Marca de los articulos base. */
    private $marca_ordenable;

    /** @var \App\Article[]  Los articulos del caso, por letra. */
    private $articulos = [];

    /**
     * Comercio propio con la configuracion base de los criterios.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->comercio = $this->comercioConTienda();
        $this->configurar([]);
        $this->ordenable = $this->categoria($this->comercio, 'Ordenable');
        $this->marca_ordenable = $this->marca($this->comercio, 'Ordenable');
    }

    /**
     * Configuracion online del comercio: la base de los criterios pisada con `$cambios`.
     *
     * @param  array  $cambios
     * @return void
     */
    private function configurar(array $cambios)
    {
        OnlineConfiguration::where('user_id', $this->comercio->id)->update(array_merge([
            'show_articles_without_stock' => 1,
            'stock_null_equal_0'          => 0,
            'ignorar_stock'               => 0,
            'permitir_pedidos_sin_stock'  => 0,
            'register_to_buy'             => 0,
        ], $cambios));
    }

    /**
     * Crea un articulo de la categoria con fecha de alta explicita.
     *
     * @param  string  $letra
     * @param  int|null  $stock
     * @param  string  $fecha
     * @param  array  $atributos
     * @return \App\Article
     */
    private function crear($letra, $stock, $fecha, array $atributos = [])
    {
        $articulo = $this->articulo($this->comercio, array_merge([
            'name'        => $letra,
            'stock'       => $stock,
            'category_id' => $this->ordenable->id,
            'brand_id'    => $this->marca_ordenable,
        ], $atributos));

        DB::table('articles')->where('id', $articulo->id)->update(['created_at' => $fecha.' 10:00:00']);

        return $this->articulos[$letra] = $articulo;
    }

    /**
     * Los cinco articulos de la base de los criterios.
     *
     * @param  string  $prefijo  Antepuesto al nombre (la busqueda usa "Tornillo X ").
     * @return void
     */
    private function armarBase($prefijo = '')
    {
        foreach ([
            ['A', 0, '2026-01-01', 100],
            ['B', 5, '2026-01-02', 300],
            ['C', null, '2026-01-03', 200],
            ['D', -2, '2026-01-04', 50],
            ['E', 3, '2026-01-05', 400],
        ] as [$letra, $stock, $fecha, $precio]) {
            $this->crear($letra, $stock, $fecha, ['final_price' => $precio]);
            DB::table('articles')->where('id', $this->articulos[$letra]->id)->update(['name' => $prefijo.$letra]);
        }
    }

    /**
     * Los ids de las letras pedidas, en ese orden.
     *
     * @param  string  $letras  Por ejemplo 'ECBDA'.
     * @return array
     */
    private function ids($letras)
    {
        return array_map(function ($letra) {
            return $this->articulos[$letra]->id;
        }, str_split($letras));
    }

    /** @return array  Ids que devuelve el listado de la categoria, en orden. */
    private function deCategoria($orden, $pagina = 1)
    {
        $url = '/api/articles/from-category/'.$this->ordenable->id.'/0/0/0/'.$orden.'/'.$this->comercio->id.'?page='.$pagina;

        return array_column($this->getJson($url)->assertStatus(200)->json('articles.data'), 'id');
    }

    /** @return array  Ids que devuelve la busqueda, en orden. */
    private function deBusqueda($texto)
    {
        $url = '/api/articles/search/'.rawurlencode($texto).'/'.$this->comercio->id;

        return array_column($this->getJson($url)->assertStatus(200)->json('articles.data'), 'id');
    }

    /* CA1 */
    public function test_categoria_por_fecha_pone_disponibles_primero()
    {
        $this->armarBase();

        $this->assertSame($this->ids('ECBDA'), $this->deCategoria('fecha-mayor-menor'));
        $this->assertSame($this->ids('BCEAD'), $this->deCategoria('fecha-menor-mayor'));
    }

    /* CA2 */
    public function test_categoria_por_precio_y_nombre()
    {
        $this->armarBase();

        $this->assertSame($this->ids('CBEDA'), $this->deCategoria('precio-menor-mayor'));
        $this->assertSame($this->ids('EBCAD'), $this->deCategoria('precio-mayor-menor'));
        $this->assertSame($this->ids('BCEAD'), $this->deCategoria('a-z'));
        $this->assertSame($this->ids('ECBDA'), $this->deCategoria('z-a'));
    }

    /* CA3 */
    public function test_marca()
    {
        $this->armarBase();
        $url = '/api/articles/from-brand/'.$this->marca_ordenable.'/fecha-mayor-menor/'.$this->comercio->id;

        $ids = array_column($this->getJson($url)->assertStatus(200)->json('articles.data'), 'id');

        $this->assertSame($this->ids('ECBDA'), $ids);
    }

    /* CA4 */
    public function test_busqueda_una_y_dos_palabras()
    {
        $this->armarBase('Tornillo X ');

        $this->assertSame($this->ids('BCEAD'), $this->deBusqueda('Tornillo'));
        $this->assertSame($this->ids('BCEAD'), $this->deBusqueda('Tornillo X'));
    }

    /* CA5 */
    public function test_home_ultimos_subidos_y_carruseles_intactos()
    {
        $this->armarBase();
        DB::table('articles')->where('user_id', $this->comercio->id)->update(['featured' => 1, 'in_offer' => 1]);

        $respuesta = $this->getJson('/api/articles/featured-last-uploads/'.$this->comercio->id.'?page=1')
            ->assertStatus(200);
        $destacados = array_column($respuesta->json('featured'), 'id');
        $ofertas = array_column($respuesta->json('in_offer'), 'id');

        $this->assertSame($this->ids('ECBDA'), array_column($respuesta->json('articles.data'), 'id'));

        request()->merge(['commerce_id' => $this->comercio->id]);
        $this->assertSame(HomeHelper::getFeatured($this->comercio->id)->pluck('id')->all(), $destacados);
        $this->assertSame(HomeHelper::getInOffer($this->comercio->id)->pluck('id')->all(), $ofertas);
        /* Los carruseles curados conservan su orden propio: el agotado A sigue adelante. */
        $this->assertSame($this->ids('ABCDE'), $destacados);
        $this->assertSame($this->ids('ABCDE'), $ofertas);
    }

    /* CA6 */
    public function test_paginacion_estable_con_misma_fecha()
    {
        $con_stock = [];
        $sin_stock = [];
        for ($i = 0; $i < 14; $i++) {
            /* Intercalados a proposito: el id solo no alcanza para agrupar. */
            $stock = $i % 2;
            $articulo = $this->crear('P'.$i, $stock, '2026-02-01');
            if ($stock) {
                $con_stock[] = $articulo->id;
            } else {
                $sin_stock[] = $articulo->id;
            }
        }

        $pagina_1 = $this->deCategoria('fecha-mayor-menor', 1);
        $pagina_2 = $this->deCategoria('fecha-mayor-menor', 2);

        $this->assertCount(12, $pagina_1);
        $this->assertCount(2, $pagina_2);
        $this->assertSame(array_merge($con_stock, $sin_stock), array_merge($pagina_1, $pagina_2));
    }

    /* CA7 */
    public function test_null_igual_cero()
    {
        $this->configurar(['stock_null_equal_0' => 1]);
        $this->armarBase();

        $this->assertSame($this->ids('EBDCA'), $this->deCategoria('fecha-mayor-menor'));
    }

    /* CA8 */
    public function test_a_consultar_entre_disponibles_y_agotados()
    {
        $this->assertTrue(
            ConsultaStockHelper::disponible(),
            'La base de testing no tiene el esquema de consultas de stock: aplicar la migracion de Empresa.'
        );
        $this->configurar(['permitir_pedidos_sin_stock' => 1]);
        $this->armarBase();

        $this->assertSame($this->ids('ECBAD'), $this->deCategoria('fecha-mayor-menor'));
    }

    /* CA9 */
    public function test_variantes_visibles()
    {
        $this->crear('A', 0, '2026-01-01');
        $this->crear('B', 5, '2026-01-02');
        /* Padres V1..V4: el stock del padre contradice a proposito al de sus variantes. */
        foreach ([
            ['1', 0, '2026-01-03', [[4, 0], [0, 0]]],
            ['2', 10, '2026-01-04', [[0, 0], [0, 0]]],
            ['3', 0, '2026-01-05', [[null, 0]]],
            ['4', 10, '2026-01-06', [[6, 1], [0, 0]]],
        ] as [$letra, $stock, $fecha, $variantes]) {
            $padre = $this->crear($letra, $stock, $fecha);
            foreach ($variantes as [$stock_variante, $oculta]) {
                DB::table('article_variants')->insert([
                    'article_id' => $padre->id,
                    'stock'      => $stock_variante,
                    'oculta'     => $oculta,
                ]);
            }
        }

        $this->assertSame($this->ids('31B42A'), $this->deCategoria('fecha-mayor-menor'));
    }

    /* CA10 */
    public function test_reserva_activa()
    {
        $this->assertTrue(ReservaStockWebHelper::disponible(), 'Aplicar la migracion de reservas de Empresa a la base de testing.');
        $this->crear('2', 1, '2026-01-01');
        $this->crear('1', 2, '2026-01-02');
        DB::table('order_stock_reservations')->insert([
            'user_id'    => $this->comercio->id,
            'order_id'   => 999999999,
            'article_id' => $this->articulos['1']->id,
            'amount'     => 2,
        ]);

        $this->assertSame($this->ids('12'), $this->deCategoria('fecha-mayor-menor'));

        $this->configurar(['reservar_stock_pedidos_web' => 1, 'reserva_stock_tienda_protocolo' => 1]);

        $this->assertSame($this->ids('21'), $this->deCategoria('fecha-mayor-menor'));
    }

    /* CA11: con la tienda ocultando agotados o ignorando el stock, se ve lo mismo que antes. */
    public function test_sin_cambio_con_ignorar_stock_o_sin_mostrar_agotados()
    {
        $this->armarBase('Tornillo X ');

        $this->configurar(['ignorar_stock' => 1]);
        $this->assertSame($this->ids('EDCBA'), $this->deCategoria('fecha-mayor-menor'));
        $this->assertEqualsCanonicalizing($this->ids('ABCDE'), $this->deBusqueda('Tornillo'));

        $this->configurar(['show_articles_without_stock' => 0]);
        $this->assertSame($this->ids('ECB'), $this->deCategoria('fecha-mayor-menor'));
        $this->assertEqualsCanonicalizing($this->ids('BCE'), $this->deBusqueda('Tornillo'));
    }

    /* CA11 (D4): sin prioridad activa, el scope no toca la consulta SQL. */
    public function test_scope_no_toca_la_consulta_sin_prioridad()
    {
        request()->merge(['commerce_id' => $this->comercio->id]);

        foreach ([['ignorar_stock' => 1], ['show_articles_without_stock' => 0]] as $cambios) {
            $this->configurar($cambios);
            $consulta = function () {
                return Article::where('user_id', $this->comercio->id)->orderBy('created_at', 'DESC');
            };

            $this->assertSame($consulta()->toSql(), $consulta()->stockPrimero()->toSql());
        }
    }

    /* CA12: golonorte muestra el stock del deposito 1, y el orden tiene que mirar lo mismo. */
    public function test_golonorte_deposito_1()
    {
        $anterior = [getenv('APP_URL'), $_ENV['APP_URL'] ?? null, $_SERVER['APP_URL'] ?? null];
        $url = 'https://api.golonorte.com.ar';
        putenv('APP_URL='.$url);
        $_ENV['APP_URL'] = $_SERVER['APP_URL'] = $url;

        try {
            $this->assertSame($url, env('APP_URL'));
            if (!DB::table('addresses')->where('id', 1)->exists()) {
                DB::table('addresses')->insert(['id' => 1, 'street' => 'Deposito 1', 'user_id' => $this->comercio->id]);
            }
            $this->crear('2', 0, '2026-01-01');
            $this->crear('1', 10, '2026-01-02');
            foreach (['1' => 0, '2' => 3] as $letra => $cantidad) {
                DB::table('address_article')->insert([
                    'article_id' => $this->articulos[$letra]->id,
                    'address_id' => 1,
                    'amount'     => $cantidad,
                ]);
            }

            $this->assertSame($this->ids('21'), $this->deCategoria('fecha-mayor-menor'));
        } finally {
            putenv($anterior[0] === false ? 'APP_URL' : 'APP_URL='.$anterior[0]);
            $_ENV['APP_URL'] = $anterior[1];
            $_SERVER['APP_URL'] = $anterior[2];
        }
    }
}
