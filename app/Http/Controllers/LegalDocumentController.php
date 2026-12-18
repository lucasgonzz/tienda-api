<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Helpers\Legal\LegalCommerceData;
use App\Http\Controllers\Helpers\Legal\LegalDocuments;
use App\Http\Controllers\Helpers\Seo\SeoContexto;

/**
 * Endpoint público de los textos legales de la tienda (misión tienda-legales-devoluciones).
 *
 * `GET /api/legal-documents/{commerce_id}` lo consume tienda-spa para dibujar términos y
 * condiciones, política de privacidad y política de devoluciones con los datos reales del
 * comercio. La lógica vive en `LegalCommerceData` y `LegalDocuments`; acá sólo se arma la respuesta.
 *
 * Contrato aditivo: no cambia `GET /api/commerce/{id}` ni el JSON de `/api/seo/pagina`.
 */
class LegalDocumentController extends Controller
{
    /**
     * GET /api/legal-documents/{commerce_id}
     *
     * 404 si el comercio no existe o no tiene tienda online (mismo criterio que /api/seo/pagina).
     *
     * @param  int|string  $commerce_id
     * @return \Illuminate\Http\JsonResponse
     */
    function index($commerce_id)
    {
        // El contexto de SEO ya trae el comercio con sucursales y configuración online.
        $ctx = SeoContexto::armar($commerce_id, null);
        if (is_null($ctx)) {
            return response()->json(['message' => 'El comercio no tiene tienda online.'], 404);
        }

        $data = LegalCommerceData::from_commerce($ctx->commerce);

        return response()->json([
            'version'   => 1,
            'commerce'  => [
                'display_name' => $data->display_name,
                'legal_name'   => $data->legal_name,
                'tax_id'       => $data->tax_id,
                'address'      => $data->address,
                'email'        => $data->email,
                'phone'        => $data->phone,
            ],
            'documents' => (new LegalDocuments($data))->all(),
        ], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
