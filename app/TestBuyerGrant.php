<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * Autorización explícita de un comprador de prueba (misión tiendas-comprador-prueba).
 *
 * Una fila dice «este comprador sintético puede entrar a la tienda de este comercio, lo autorizó fulano
 * por tal motivo, hasta tal fecha». Sin una fila vigente (no revocada, no vencida y del mismo comercio
 * que el comprador) el comprador de prueba no entra ni conserva una sesión abierta.
 *
 * La tabla la crea empresa-api; el nombre sale de `config('comprador_prueba.tabla_grants')`, así que si
 * esa configuración apunta a una tabla inexistente la función queda deshabilitada.
 *
 * Columnas: `owner_id` (comercio = users.id; no se llama `user_id` a propósito, para que el asistente de
 * datos de empresa no exponga la tabla), `buyer_id`, `authorized_by`, `reason`, `expires_at`,
 * `revoked_at`, `revoked_by`, `revoke_reason`, `last_used_at`.
 */
class TestBuyerGrant extends Model
{
    /** Se permite la asignación masiva de todas las columnas (los datos los arma el helper, no un request). */
    protected $guarded = [];

    /** Columnas de fecha que se leen como Carbon. */
    protected $casts = [
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    /**
     * Nombre de la tabla, tomado de la configuración en cada uso (no fijo por proceso).
     *
     * @return string
     */
    public function getTable()
    {
        return config('comprador_prueba.tabla_grants', 'test_buyer_grants');
    }

    /**
     * Scope estándar de los modelos de la tienda; este modelo no expone relaciones.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return void
     */
    public function scopeWithAll($query) {}
}
