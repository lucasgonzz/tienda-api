<?php

namespace Tests\Unit;

use App\Article;
use App\Condition;
use App\Http\Controllers\Helpers\Seo\SeoProducto;
use Tests\TestCase;

/**
 * Helpers puros de SeoProducto (mision tienda-seo-ia, CA17): GTIN valido, titulo del feed y
 * condicion del articulo. Sin base de datos: los modelos se arman en memoria.
 *
 * Test de aceptacion escrito ANTES de la implementacion: la clase SeoProducto todavia no existe.
 */
class SeoProductoTest extends TestCase
{
    /**
     * GTIN validos: EAN-13, EAN-8 y UPC-A con digito verificador correcto.
     *
     * @return array<string, array{0: string}>
     */
    public function gtinsValidos()
    {
        return [
            'EAN-13' => ['7791234567898'],
            'EAN-8'  => ['96385074'],
            'UPC-A'  => ['012345678905'],
        ];
    }

    /**
     * @dataProvider gtinsValidos
     */
    public function test_gtin_valido_se_devuelve_tal_cual(string $codigo)
    {
        $this->assertSame($codigo, SeoProducto::gtin($codigo));
    }

    /**
     * Entradas que no son GTIN: verificador malo, prefijo de uso interno, largo incorrecto, basura, vacio y null.
     *
     * @return array<string, array{0: mixed}>
     */
    public function gtinsInvalidos()
    {
        return [
            'digito verificador malo' => ['7790000000011'],
            'prefijo interno 2'       => ['2000000000008'],
            '11 digitos'              => ['04210000526'],
            'con guiones'             => ['779-123'],
            'cadena vacia'            => [''],
            'null'                    => [null],
        ];
    }

    /**
     * @dataProvider gtinsInvalidos
     */
    public function test_gtin_invalido_es_null($codigo)
    {
        $this->assertNull(SeoProducto::gtin($codigo));
    }

    /** El titulo del feed pasa a "Tipo Titulo" solo si el nombre viene todo en mayusculas. */
    public function test_titulo_para_feed()
    {
        $this->assertSame('Colosso Rosé', SeoProducto::tituloParaFeed('COLOSSO ROSÉ'));
        $this->assertSame('Malbec DOC', SeoProducto::tituloParaFeed('Malbec DOC'));
    }

    /**
     * Un articulo en memoria con (o sin) su relacion `condition`.
     *
     * @param  string|null  $nombre_condicion
     * @return \App\Article
     */
    protected function articuloConCondicion($nombre_condicion)
    {
        $articulo = new Article;
        $articulo->setRelation('condition', is_null($nombre_condicion) ? null : new Condition(['name' => $nombre_condicion]));
        return $articulo;
    }

    /** La condicion se deduce del nombre de la condicion del articulo (D9), sin distinguir mayusculas. */
    public function test_condicion_del_articulo()
    {
        $this->assertSame('used', SeoProducto::condicion($this->articuloConCondicion('USADO')));
        $this->assertSame('refurbished', SeoProducto::condicion($this->articuloConCondicion('Reacondicionado')));
        $this->assertSame('new', SeoProducto::condicion($this->articuloConCondicion('Nuevo')));
        $this->assertSame('new', SeoProducto::condicion($this->articuloConCondicion(null)));
    }
}
