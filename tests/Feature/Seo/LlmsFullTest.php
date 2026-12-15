<?php

namespace Tests\Feature\Seo;

use App\Bodega;
use App\Cepa;
use App\User;
use App\Http\Controllers\Helpers\Seo\SeoContexto;
use App\Http\Controllers\Helpers\Seo\SeoLlms;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/seo/llms-full/{commerce_id} (mision tienda-seo-ia, CA3 a CA5): el catalogo completo
 * en texto, con la misma regla de precio publico que el JSON-LD de la ficha.
 *
 * Tests de aceptacion escritos ANTES de la implementacion: hoy la ruta no existe.
 */
class LlmsFullTest extends TestCase
{
    use DatabaseTransactions;
    use ArmaTiendaParaSeo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armarComercio();
        Cache::flush();
    }

    /**
     * El cuerpo de /api/seo/llms-full, validando 200 y text/plain (cache vacia antes de pedirlo).
     *
     * @return string
     */
    protected function llmsFull()
    {
        Cache::flush();
        $respuesta = $this->get('/api/seo/llms-full/'.$this->comercio->id.'?sitio='.urlencode('https://mitienda.test'));
        $respuesta->assertStatus(200);
        $this->assertStringStartsWith('text/plain', $respuesta->headers->get('Content-Type'));
        return $respuesta->getContent();
    }

    /**
     * La URL canonica de la ficha de un articulo del test.
     *
     * @param  \App\Article  $articulo
     * @return string
     */
    protected function urlFicha($articulo)
    {
        return 'https://mitienda.test/articulos/'.$articulo->slug.'/'.$this->comercio->id;
    }

    /** CA3: la linea del producto bajo su categoria y subcategoria, y sin lo que la tienda no muestra. */
    public function test_ca3_catalogo_con_precios_agrupado_y_sin_lo_que_no_se_muestra()
    {
        $categoria = $this->categoria('Vinos');
        $sub = $this->subcategoria($categoria, 'Rosados');
        $bodega = Bodega::create(['name' => 'Sottano', 'user_id' => $this->comercio->id]);
        $cepa = Cepa::create(['name' => 'Malbec', 'user_id' => $this->comercio->id]);

        $visible = $this->articulo('Colosso Test', [
            'final_price'     => 94000,
            'category_id'     => $categoria->id,
            'sub_category_id' => $sub->id,
            'bodega_id'       => $bodega->id,
            'cepa_id'         => $cepa->id,
        ]);
        $offline = $this->articulo('Oculto Offline', ['online' => 0, 'category_id' => $categoria->id]);
        $inactivo = $this->articulo('Oculto Inactivo', ['status' => 'inactive', 'category_id' => $categoria->id]);
        // Otro comercio: la base no trae un segundo usuario, asi que se crea uno adentro de la transaccion del test.
        $otro_comercio = User::create([
            'name'         => 'Otro Comercio',
            'company_name' => 'Otro Comercio',
            'email'        => 'otro-'.$this->sufijo.'@mitienda.test',
            'password'     => 'sin-uso',
        ]);
        $ajeno = $this->articulo('Oculto Ajeno', ['user_id' => $otro_comercio->id, 'category_id' => $categoria->id]);

        $cuerpo = $this->llmsFull();

        $this->assertStringContainsString(
            '- [Colosso Test]('.$this->urlFicha($visible).') — $ 94.000 · Disponible · Bodega: Sottano · Cepa: Malbec',
            $cuerpo
        );
        $this->assertStringContainsString("## ".$categoria->name."\n", $cuerpo);
        $this->assertStringContainsString("### ".$sub->name."\n", $cuerpo);
        $this->assertStringContainsString('Actualizado el ', $cuerpo);
        $this->assertStringStartsWith('# Vinoteca Test — catálogo completo', $cuerpo);

        $this->assertStringNotContainsString('Oculto Offline', $cuerpo);
        $this->assertStringNotContainsString('Oculto Inactivo', $cuerpo);
        $this->assertStringNotContainsString('Oculto Ajeno', $cuerpo);
    }

    /** CA4a: con precios solo para registrados no sale ningun importe y se avisa. */
    public function test_ca4_solo_registrados_no_publica_precios()
    {
        $this->articulo('Colosso Privado', ['final_price' => 94000]);
        $this->visibilidad('only_registered', 1);

        $cuerpo = $this->llmsFull();

        $this->assertStringContainsString('Colosso Privado', $cuerpo);
        $this->assertStringNotContainsString('$ ', $cuerpo);
        $this->assertStringContainsString('Los precios se ven en la tienda al iniciar sesión.', $cuerpo);
    }

    /** CA4b: un articulo con precio pausado sale sin importe y los demas con importe. */
    public function test_ca4_precio_pausado_sale_sin_importe()
    {
        $this->articulo('Pausado Test', ['final_price' => 11111, 'precio_pausado' => 1]);
        $this->articulo('Normal Test', ['final_price' => 22222]);

        $lineas = explode("\n", $this->llmsFull());

        $pausado = array_values(array_filter($lineas, function ($l) { return strpos($l, '[Pausado Test]') !== false; }));
        $normal = array_values(array_filter($lineas, function ($l) { return strpos($l, '[Normal Test]') !== false; }));
        $this->assertCount(1, $pausado);
        $this->assertCount(1, $normal);
        $this->assertStringNotContainsString('$ ', $pausado[0]);
        $this->assertStringContainsString('$ 22.222', $normal[0]);
    }

    /** CA4c: con la extension de rangos de cantidad el precio publico no se calcula: sin importes. */
    public function test_ca4_con_extension_de_rangos_no_publica_precios()
    {
        $this->articulo('Con Rangos', ['final_price' => 94000]);

        // Misma forma de prender la extension que PreciosAlAnonimoConRangosTest.
        $slug = 'lista_de_precios_por_rango_de_cantidad_vendida';
        $extencion_id = DB::table('extencion_empresas')->where('slug', $slug)->value('id');
        if (is_null($extencion_id)) {
            $extencion_id = DB::table('extencion_empresas')->insertGetId(['name' => 'Rangos', 'slug' => $slug]);
        }
        DB::table('extencion_empresa_user')->insert([
            'extencion_empresa_id' => $extencion_id,
            'user_id'              => $this->comercio->id,
        ]);

        $cuerpo = $this->llmsFull();

        $this->assertStringContainsString('Con Rangos', $cuerpo);
        $this->assertStringNotContainsString('$ ', $cuerpo);
    }

    /** CA5: el tope corta la lista y lo dice en una linea con el total. */
    public function test_ca5_tope_de_productos()
    {
        // Se deja el comercio con solo 3 articulos para contar exacto (la transaccion lo deshace).
        \App\Article::where('user_id', $this->comercio->id)->delete();
        $this->articulo('Tope Uno');
        $this->articulo('Tope Dos');
        $this->articulo('Tope Tres');

        $ctx = SeoContexto::armar($this->comercio->id, 'https://mitienda.test');
        // Convencion de SeoSitemap: el helper se instancia con el contexto y el tope es el argumento del metodo.
        $cuerpo = (new SeoLlms($ctx))->catalogoCompleto(2);

        $this->assertSame(2, preg_match_all('/^- \[Tope /m', $cuerpo));
        $this->assertStringContainsString('> Se muestran 2 de 3 productos.', $cuerpo);
    }

    /** CA5: corchetes del nombre escapados y parentesis fuera de la URL. */
    public function test_ca5_escape_de_markdown_en_nombre_y_url()
    {
        $articulo = $this->articulo('Vino [Edición] (2020)', ['slug' => 'vino-(2020)-'.$this->sufijo]);

        $cuerpo = $this->llmsFull();

        $this->assertStringContainsString('[Vino \[Edición\] (2020)](', $cuerpo);
        $this->assertStringContainsString('vino-%282020%29-'.$this->sufijo, $cuerpo);
        $this->assertStringNotContainsString('vino-(2020)-'.$this->sufijo.'/', $cuerpo);
    }
}
