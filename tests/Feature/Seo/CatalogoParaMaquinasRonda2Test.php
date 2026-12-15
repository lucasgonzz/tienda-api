<?php

namespace Tests\Feature\Seo;

use App\Buyer;
use App\Client;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\ReservaStockWebHelper;
use App\Http\Controllers\Helpers\Seo\SeoFeedGoogle;
use App\PriceType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ronda 2 de la mision tienda-seo-ia: correcciones de la revision de llms.txt, llms-full.txt y el
 * feed de Google (privacidad de la cache, consultas con reserva de stock y feed XML).
 */
class CatalogoParaMaquinasRonda2Test extends TestCase
{
    use DatabaseTransactions;
    use ArmaTiendaParaSeo;

    /** Precio publico (columna `final_price`) que ve el anonimo. */
    const PRECIO_ANONIMO = 1234.5;

    /** Precio de la lista personal del comprador: jamas puede quedar en la cache publica. */
    const PRECIO_PERSONAL = 4321.5;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armarComercio();
        Cache::flush();
    }

    /**
     * Los endpoints de texto cacheados.
     *
     * @return array
     */
    public function textosCacheados()
    {
        return [
            'llms'        => ['llms'],
            'llms-full'   => ['llms-full'],
            'feed-google' => ['feed-google'],
        ];
    }

    /**
     * Un comprador logueado vinculado a un Client con una lista oculta al publico que paga
     * PRECIO_PERSONAL por el articulo recibido.
     *
     * @param  \App\Article  $articulo
     * @return \App\Buyer
     */
    private function compradorConListaPersonal($articulo)
    {
        $lista = new PriceType;
        $lista->name = 'Lista Personal '.$this->sufijo;
        $lista->position = 9999;
        $lista->ocultar_al_publico = 1;
        $lista->user_id = $this->comercio->id;
        $lista->save();
        $articulo->price_types()->attach($lista->id, ['final_price' => self::PRECIO_PERSONAL]);

        $client = Client::create(['name' => 'Cliente Personal '.$this->sufijo, 'user_id' => $this->comercio->id]);
        $client->price_type_id = $lista->id;
        $client->save();

        return Buyer::create([
            'name'                    => 'Comprador Personal '.$this->sufijo,
            'email'                   => 'seo-'.Str::random(10).'@test.local',
            'comercio_city_client_id' => $client->id,
            'user_id'                 => $this->comercio->id,
        ]);
    }

    /**
     * Hallazgo 1: un comprador logueado que pide el catalogo para maquinas NO deja sus precios en
     * la cache publica: el siguiente anonimo ve el precio anonimo.
     *
     * @dataProvider textosCacheados
     */
    public function test_el_precio_de_un_comprador_logueado_no_llega_a_la_cache_publica(string $endpoint)
    {
        $articulo = $this->articulo('Privado '.$this->sufijo, ['final_price' => self::PRECIO_ANONIMO]);
        $this->imagen($articulo, 'https://cdn.test/privado.jpg');
        $comprador = $this->compradorConListaPersonal($articulo);
        $url = '/api/seo/'.$endpoint.'/'.$this->comercio->id.'?sitio='.urlencode('https://mitienda.test');

        // El comprador pide con su sesion.
        $this->actingAs($comprador, 'buyer');
        $this->get($url)->assertStatus(200);

        // Despues pide un anonimo (sin sesion y sin la memoria de precios del request anterior).
        Auth::guard('buyer')->forgetUser();
        ArticleHelper::olvidar_visibilidad_del_anonimo();
        $anonimo = $this->get($url);
        $anonimo->assertStatus(200);

        $this->assertStringNotContainsString('4321', $anonimo->getContent(), 'El precio personal quedo en la cache publica.');
        if ($endpoint === 'llms-full') {
            $this->assertStringContainsString('1.234,50', $anonimo->getContent(), 'El anonimo tiene que ver el precio publico.');
        } elseif ($endpoint === 'feed-google') {
            $this->assertStringContainsString('1234.50 ARS', $anonimo->getContent(), 'El anonimo tiene que ver el precio publico.');
        }
    }

    /**
     * Hallazgo 1 (el otro orden): con la cache ya caliente por un anonimo, el comprador logueado
     * tampoco recibe de la cache publica nada que dependa de el, y la cache sigue siendo anonima.
     *
     * @dataProvider textosCacheados
     */
    public function test_la_cache_anonima_se_conserva_si_pide_un_comprador(string $endpoint)
    {
        $articulo = $this->articulo('Privado B '.$this->sufijo, ['final_price' => self::PRECIO_ANONIMO]);
        $this->imagen($articulo, 'https://cdn.test/privado-b.jpg');
        $comprador = $this->compradorConListaPersonal($articulo);
        $url = '/api/seo/'.$endpoint.'/'.$this->comercio->id.'?sitio='.urlencode('https://mitienda.test');

        $primera = $this->get($url)->assertStatus(200)->getContent();

        $this->actingAs($comprador, 'buyer');
        $this->get($url)->assertStatus(200);

        Auth::guard('buyer')->forgetUser();
        ArticleHelper::olvidar_visibilidad_del_anonimo();
        $this->assertSame($primera, $this->get($url)->getContent());
        $this->assertStringNotContainsString('4321', $primera);
    }

    /**
     * Deja la reserva de stock web activa en el comercio y arma `$cantidad` articulos con deposito
     * principal y una reserva ajena: los pares pares quedan sin disponible (reservado = fisico).
     *
     * @param  int  $cantidad
     * @return array<int, \App\Article>
     */
    private function articulosConReserva($cantidad)
    {
        $this->configurar([
            'reservar_stock_pedidos_web'     => 1,
            'reserva_stock_erp_protocolo'    => 1,
            'reserva_stock_tienda_protocolo' => 1,
            'show_articles_without_stock'    => 1,
        ]);

        $deposito = DB::table('addresses')->insertGetId([
            'user_id' => $this->comercio->id, 'street' => 'Deposito SEO '.$this->sufijo, 'default_address' => 1,
        ]);
        $deposito = ReservaStockWebHelper::deposito_principal($this->comercio->id);

        $articulos = [];
        for ($i = 0; $i < $cantidad; $i++) {
            $articulo = $this->articulo('Reserva '.$this->sufijo.' '.$i);
            $this->imagen($articulo, 'https://cdn.test/reserva'.$i.'.jpg');
            DB::table('address_article')->insert(['address_id' => $deposito, 'article_id' => $articulo->id, 'amount' => 5]);
            DB::table('order_stock_reservations')->insert([
                'user_id' => $this->comercio->id, 'order_id' => 900000 + $i, 'article_id' => $articulo->id,
                'article_variant_id' => null, 'address_id' => $deposito, 'amount' => ($i % 2 === 0) ? 5 : 2,
            ]);
            $articulos[] = $articulo;
        }
        return $articulos;
    }

    /** Cantidad de consultas de un GET con la cache vacia. */
    private function consultas($url)
    {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertStatus(200);
        $cantidad = count(DB::getQueryLog());
        DB::disableQueryLog();
        return $cantidad;
    }

    /**
     * Hallazgo 2: con la reserva activa la cantidad de consultas no crece con los articulos.
     *
     * @dataProvider textosCacheados
     */
    public function test_con_reserva_activa_las_consultas_no_crecen_con_los_articulos(string $endpoint)
    {
        if ($endpoint === 'llms') {
            $this->markTestSkipped('llms.txt no recorre articulos.');
        }
        $this->articulosConReserva(3);
        $url = '/api/seo/'.$endpoint.'/'.$this->comercio->id.'?sitio='.urlencode('https://mitienda.test');
        $con_tres = $this->consultas($url);

        for ($i = 3; $i < 12; $i++) {
            $articulo = $this->articulo('Reserva Extra '.$this->sufijo.' '.$i);
            $this->imagen($articulo, 'https://cdn.test/reserva-extra'.$i.'.jpg');
            $deposito = ReservaStockWebHelper::deposito_principal($this->comercio->id);
            DB::table('address_article')->insert(['address_id' => $deposito, 'article_id' => $articulo->id, 'amount' => 5]);
            DB::table('order_stock_reservations')->insert([
                'user_id' => $this->comercio->id, 'order_id' => 910000 + $i, 'article_id' => $articulo->id,
                'article_variant_id' => null, 'address_id' => $deposito, 'amount' => 1,
            ]);
        }
        $con_doce = $this->consultas($url);

        $this->assertSame($con_tres, $con_doce, 'Con la reserva activa, sumar articulos no puede sumar consultas.');
    }

    /**
     * Hallazgo 2: la disponibilidad precalculada coincide con la del accesor `stock` de Article.
     *
     * @dataProvider textosCacheados
     */
    public function test_con_reserva_activa_la_disponibilidad_coincide_con_el_accesor(string $endpoint)
    {
        if ($endpoint === 'llms') {
            $this->markTestSkipped('llms.txt no recorre articulos.');
        }
        $articulos = $this->articulosConReserva(4);
        $url = '/api/seo/'.$endpoint.'/'.$this->comercio->id.'?sitio='.urlencode('https://mitienda.test');
        $contenido = $this->get($url)->assertStatus(200)->getContent();

        foreach ($articulos as $i => $articulo) {
            // El accesor: pares reservados por completo (0 disponible), impares con 3.
            $disponible = (float) \App\Article::find($articulo->id)->stock > 0;
            $this->assertSame($i % 2 === 1, $disponible);
        }
        // Solo los articulos de este test (la base del slot trae otros del comercio): una pieza por articulo.
        $piezas = ($endpoint === 'feed-google') ? explode('</item>', $contenido) : explode("\n", $contenido);
        $con_stock = 0;
        $sin_stock = 0;
        foreach ($piezas as $pieza) {
            if (strpos($pieza, 'Reserva '.$this->sufijo.' ') === false) {
                continue;
            }
            if (strpos($pieza, 'in_stock') !== false && strpos($pieza, 'out_of_stock') === false) {
                $con_stock++;
            } elseif (strpos($pieza, 'out_of_stock') !== false) {
                $sin_stock++;
            } elseif (strpos($pieza, 'Sin stock') !== false) {
                $sin_stock++;
            } elseif (strpos($pieza, 'Disponible') !== false) {
                $con_stock++;
            }
        }
        $this->assertSame(2, $con_stock);
        $this->assertSame(2, $sin_stock);
    }

    /** Hallazgo 3: un UTF-8 invalido no deja vacio el campo del feed (se sustituye el byte malo). */
    public function test_el_feed_sustituye_el_utf8_invalido_en_vez_de_vaciar_el_campo()
    {
        $metodo = new \ReflectionMethod(SeoFeedGoogle::class, 'xml');
        $metodo->setAccessible(true);

        $salida = $metodo->invoke(null, "Vino \xC3\x28 tinto");

        $this->assertNotSame('', $salida);
        $this->assertStringContainsString('Vino', $salida);
        $this->assertStringContainsString('tinto', $salida);
    }

    /** Hallazgo 4: el <link> y el image_link del feed salen en ASCII, igual que el sitemap. */
    public function test_el_link_y_la_imagen_del_feed_salen_en_ascii()
    {
        $categoria = $this->categoria('Añejos');
        $articulo = $this->articulo('Ñandú '.$this->sufijo, ['category_id' => $categoria->id]);
        $this->imagen($articulo, 'https://cdn.test/imágenes/ñandú.jpg');

        $xml = $this->get('/api/seo/feed-google/'.$this->comercio->id.'?sitio='.urlencode('https://mitienda.test'))
            ->assertStatus(200)->getContent();

        $this->assertSame(1, preg_match('#<link>(https://mitienda\.test/articulos/[^<]*)</link>#', $xml, $link), 'Falta el <link> de la ficha.');
        $this->assertSame(0, preg_match('/[\x80-\xFF]/', $link[1]), 'El <link> tiene bytes no ASCII: '.$link[1]);
        $this->assertSame(1, preg_match('#<g:image_link>([^<]*)</g:image_link>#', $xml, $imagen));
        $this->assertSame(0, preg_match('/[\x80-\xFF]/', $imagen[1]), 'El image_link tiene bytes no ASCII: '.$imagen[1]);
        $this->assertStringContainsString('%C3%B1', $imagen[1]);
    }
}
