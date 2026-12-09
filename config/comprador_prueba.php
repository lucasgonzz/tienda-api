<?php

/*
|--------------------------------------------------------------------------
| Comprador de prueba (misión tiendas-comprador-prueba, 26/11/2026)
|--------------------------------------------------------------------------
|
| Un «comprador de prueba» es un comprador sintético, uno por comercio, que sirve para verificar
| desde afuera cómo se comporta la tienda (producto disponible, producto agotado) sin pedirle sus
| credenciales a un cliente. Entra por el login normal, con una contraseña aleatoria, y la tienda lo
| trata distinto en CADA request: sólo funciona mientras tenga una autorización vigente (tabla
| `test_buyer_grants`), sólo en la tienda de su comercio y sólo para leer (más el carrito).
|
| Este archivo es el único lugar donde se declaran las marcas, los nombres de las tablas y las listas
| de rutas, para que la lógica (App\Http\Controllers\Helpers\TestBuyerAccessHelper) y los tests
| lean lo mismo.
|
| Las dos tablas las crea empresa-api (dueña de las migraciones); tienda-api no tiene migraciones.
| Si faltan (tienda nueva con una empresa vieja) todo queda como antes de esta función y los
| comandos se niegan con el aviso de actualizar el sistema.
*/

return [

    /*
    | Sufijo de email que marca a un comprador como «de prueba». Es un dominio reservado (RFC 2606,
    | `.invalid`): ningún correo enviado a esas direcciones puede llegar a destino.
    */
    'dominio_email' => '@comprador-prueba.invalid',

    /*
    | Tabla de autorizaciones explícitas (una fila por comprador de prueba). Si el nombre apunta a una
    | tabla que no existe, la función se considera no disponible (así se simula una empresa vieja).
    */
    'tabla_grants' => 'test_buyer_grants',

    /* Tabla de auditoría (altas, ingresos, bloqueos, cortes y revocaciones; nunca secretos). */
    'tabla_eventos' => 'test_buyer_audit_events',

    /* Días de vigencia por defecto de una autorización nueva y máximo permitido. */
    'dias_por_defecto' => 7,
    'dias_maximo' => 30,

    /*
    | Lista BLANCA de rutas que el comprador de prueba puede usar con un método que escribe (todo lo que
    | no sea GET/HEAD/OPTIONS). Se compara con `Request::is()` (patrones con `*`). Lo que no esté acá se
    | bloquea: si mañana se agrega un endpoint que escribe, queda cerrado para el comprador de prueba
    | (falla cerrada), nunca abierto.
    |
    | El carrito se permite a propósito: sólo escribe el carrito (sin mails ni avisos) y permite
    | comprobar qué pasa al agregar un producto.
    */
    'rutas_permitidas' => [
        'api/carts',
        'api/carts/*',
        'logout',
        'api/buyer/logout',
    ],

    /*
    | Rutas GET que, aun así, ESCRIBEN algo (favoritos, vistos, marcar mensajes leídos). Se bloquean
    | igual que un POST aunque el método sea de lectura.
    */
    'rutas_get_que_escriben' => [
        'api/articles/favorite/*',
        'api/articles/set-viewed/*',
        'api/messages/set-read',
    ],

    /*
    | Rutas que el comprador de prueba «acepta» sin hacer nada: se contestan 204 sin escribir ni
    | auditar. El SPA manda lotes de seguimiento cada pocos segundos y auditarlos llenaría la tabla.
    */
    'rutas_ignoradas' => [
        'api/buyer-tracking/events',
    ],

    /* Datos fijos del comprador sintético que crea `comprador-prueba:crear`. */
    'nombre_comprador' => 'Comprador de prueba',
    'apellido_comprador' => 'ComercioCity',
];
