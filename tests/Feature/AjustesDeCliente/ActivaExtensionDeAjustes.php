<?php

namespace Tests\Feature\AjustesDeCliente;

use App\User;
use Illuminate\Support\Facades\DB;

trait ActivaExtensionDeAjustes
{
    /** Registra la extensión opcional y devuelve el ID del vínculo de prueba. */
    protected function activarExtensionDeAjustes(User $comercio): int
    {
        $slug = 'descuentos_recargos_por_cliente';
        $extension_id = DB::table('extencion_empresas')->where('slug', $slug)->value('id');

        if (!$extension_id) {
            $extension_id = DB::table('extencion_empresas')->insertGetId([
                'slug' => $slug,
                'name' => 'Descuentos y recargos por cliente',
            ]);
        }

        return DB::table('extencion_empresa_user')->insertGetId([
            'extencion_empresa_id' => $extension_id,
            'user_id' => $comercio->id,
        ]);
    }
}
