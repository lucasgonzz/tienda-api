<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * Evento de auditoría del comprador de prueba (misión tiendas-comprador-prueba).
 *
 * Tipos de `event`: autorizado, login, login_denegado, otro_comercio, accion_bloqueada, sesion_cortada,
 * revocado. `detail` guarda sólo un motivo corto o «MÉTODO ruta»; NUNCA contraseñas, hashes, tokens,
 * cookies, query ni cuerpo de un request.
 *
 * La auditoría no se edita: sólo tiene `created_at`. La tabla la crea empresa-api y su nombre sale de
 * `config('comprador_prueba.tabla_eventos')`.
 */
class TestBuyerAuditEvent extends Model
{
    /** Los eventos no tienen `updated_at`: se escriben una vez y no se modifican. */
    const UPDATED_AT = null;

    /** Se permite la asignación masiva (los datos los arma el helper de auditoría). */
    protected $guarded = [];

    /**
     * Nombre de la tabla, tomado de la configuración en cada uso (no fijo por proceso).
     *
     * @return string
     */
    public function getTable()
    {
        return config('comprador_prueba.tabla_eventos', 'test_buyer_audit_events');
    }

    /**
     * Scope estándar de los modelos de la tienda; este modelo no expone relaciones.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return void
     */
    public function scopeWithAll($query) {}
}
