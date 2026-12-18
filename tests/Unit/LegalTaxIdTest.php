<?php

namespace Tests\Unit;

use App\Http\Controllers\Helpers\Legal\LegalCommerceData;
use PHPUnit\Framework\TestCase;

/**
 * Formato y validacion del CUIT que publican los textos legales (mision tienda-legales-devoluciones, CA3).
 *
 * Se asume `LegalCommerceData::format_tax_id($raw)` estatico: devuelve 'XX-XXXXXXXX-X' si el valor
 * tiene 11 digitos y el digito verificador (modulo 11) es valido, y null en cualquier otro caso.
 */
class LegalTaxIdTest extends TestCase
{
    /**
     * Un CUIT valido se formatea; uno con el verificador mal, o que no tiene 11 digitos, no se publica.
     *
     * @return void
     */
    public function test_formatea_y_valida_el_digito_verificador()
    {
        $this->assertSame('20-42354898-4', LegalCommerceData::format_tax_id('20423548984'));
        $this->assertSame('20-42354898-4', LegalCommerceData::format_tax_id('20-42354898-4'));
        $this->assertSame('20-42354898-4', LegalCommerceData::format_tax_id(' 20.42354898.4 '));
        $this->assertNull(LegalCommerceData::format_tax_id('30711985760'));
        $this->assertNull(LegalCommerceData::format_tax_id('123'));
        $this->assertNull(LegalCommerceData::format_tax_id(''));
        $this->assertNull(LegalCommerceData::format_tax_id(null));
    }
}
