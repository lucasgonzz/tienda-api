<?php

namespace Tests\Unit;

use App\Http\Controllers\Controller;
use PHPUnit\Framework\TestCase;

/**
 * Pruebas de la normalizacion del telefono del comprador (Controller::getNumber).
 * No usan base de datos: se instancia una subclase anonima del controlador base.
 * Caso real: Pesca Mayorista mostro «+549+543407669807» en el aviso de pedido nuevo.
 */
class NormalizarTelefonoDelCompradorTest extends TestCase
{
    /**
     * Llama a getNumber() sobre una subclase anonima de Controller.
     *
     * @param string $phone Telefono tal como lo escribio el comprador.
     * @return string Telefono normalizado.
     */
    private function normalizar($phone)
    {
        // Subclase anonima que expone getNumber (por si deja de ser publico).
        $controller = new class extends Controller {
            public function normalizar_telefono($phone)
            {
                return $this->getNumber($phone);
            }
        };

        return $controller->normalizar_telefono($phone);
    }

    /** CA1: un numero que ya trae «+54» no duplica el prefijo. */
    public function test_ca1_telefono_con_mas_54_no_duplica_prefijo()
    {
        $this->assertSame('+5493407669807', $this->normalizar('+543407669807'));
    }

    /** CA2: un numero sin prefijo recibe «+549» (comportamiento de siempre). */
    public function test_ca2_telefono_sin_prefijo_recibe_549()
    {
        $this->assertSame('+5493407669807', $this->normalizar('3407669807'));
    }

    /** CA3: un numero que empieza con «9» queda con un solo «9» (comportamiento de siempre). */
    public function test_ca3_telefono_con_9_inicial_queda_igual()
    {
        $this->assertSame('+5493407669807', $this->normalizar('93407669807'));
    }

    /** CA4: espacios y guiones se descartan y el «+54 9» no se duplica. */
    public function test_ca4_telefono_con_espacios_y_guiones()
    {
        $this->assertSame('+5493416221390', $this->normalizar('+54 9 341 622-1390'));
    }

    /** CA5: el «0» de larga distancia se saca. */
    public function test_ca5_telefono_con_cero_de_larga_distancia()
    {
        $this->assertSame('+5493416221390', $this->normalizar('03416221390'));
    }

    /** CA6: un numero que ya empieza con «549» no duplica el prefijo. */
    public function test_ca6_telefono_con_549_sin_mas()
    {
        $this->assertSame('+5493416221390', $this->normalizar('5493416221390'));
    }
}
