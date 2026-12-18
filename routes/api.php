<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;

// Home
Route::get('/articles/featured-last-uploads/{commerce_id}',
	'HomeController@featuredLastUploads'
);
Route::get('/categories/{commerce_id}',
	'HomeController@categories'
);
Route::get('/brands/{commerce_id}',
	'HomeController@brands'
);
Route::get('/articles/from-brand/{brand_id}/{order_by}/{commerce_id}',
	'HomeController@articlesFromBrand'
);
Route::get('/sub-categories/{category_id}',
	'HomeController@subCategories'
);
Route::get('/articles/from-category/{category_id}/{sub_category_id}/{bodega_id}/{cepa_id}/{order_by}/{commerce_id}',
	'HomeController@articlesFromCategory'
);
Route::get('/titles/{commerce_id}',
	'TitleController@index'
);
Route::get('/platelets/{commerce_id}',
	'PlateletController@index'
);

// Selector público de compatibilidad con el catálogo del comercio.
Route::get('/vehicle-compatibility/{commerce_id}', 'VehicleCompatibilityController@options')->whereNumber('commerce_id');
// Catálogo completo (marcas, modelos y versiones) para «Mis vehículos» y el select de versión.
Route::get('/vehicle-compatibility/{commerce_id}/catalog', 'VehicleCompatibilityController@catalog')->whereNumber('commerce_id');
Route::post('/vehicle-compatibility/{commerce_id}/plate', 'VehicleCompatibilityController@plate')->whereNumber('commerce_id');

// Commerce
Route::get('/commerce/reserva-stock-capability/{commerce_id}', 'CommerceController@reservaStockCapability')->where('commerce_id', '[0-9]+');
Route::get('/commerce/{commerce_id}',
	'CommerceController@commerce'
);
Route::get('/commerce/workdays/{commerce_id}',
	'CommerceController@workdays'
);

// Textos legales de la tienda (mision tienda-legales-devoluciones): terminos, privacidad y devoluciones
// con los datos reales del comercio. Los llaman navegadores de compradores: queda en el grupo `api`
// con su throttle por IP (no se le saca).
Route::get('/legal-documents/{commerce_id}', 'LegalDocumentController@index')->where('commerce_id', '[0-9]+');

// SEO (mision seo-tiendas, 23/9/2026). Las consume seo.php, la capa PHP del dist de tienda-spa,
// para armarle a los crawlers el head y un cuerpo estatico con links reales. El contrato (las
// nueve claves de `pagina` y el XML de `sitemap`) esta en el docblock de SeoPaginas.
//
// Publicas, sin auth: las llama el servidor de la tienda, nunca un comprador.
//
// 🔴 El withoutMiddleware('throttle:api') es por el mismo motivo que buyer-tracking/events,
// pero al reves: aca TODAS las requests vienen de UNA sola IP (el servidor donde corre
// seo.php), asi que el cubo de 60 por minuto por IP del grupo `api` le pondria techo a lo que
// Google puede recorrer de la tienda entera. Cada ruta conserva su throttle propio.
//
// El tercer parametro del throttle (el prefijo) les da un cubo aparte a cada una: sin el,
// Laravel usa la misma clave (dominio + IP) para todos los `throttle:N,M` y las visitas a
// `pagina` le comerian el cupo a `sitemap` (y a /buyer, que es 20 por minuto).
Route::get('/seo/pagina/{commerce_id}', 'SeoController@pagina')
	->where('commerce_id', '[0-9]+')
	->middleware('throttle:120,1,seo-pagina')
	->withoutMiddleware('throttle:api');
// Mision og-imagen-android: las dos rutas de imagen no abren sesion ni mandan cookies aunque el
// Referer/Origin sea un dominio "stateful" de Sanctum (la tienda): una imagen publica con Set-Cookie
// no es cacheable por los proxies y WhatsApp la trata distinto.
Route::get('/seo/imagen-compartir', 'SeoController@imagenCompartir')
	->middleware('throttle:120,1,seo-imagen-compartir')
	->withoutMiddleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class, 'throttle:api']);
// Ruta nueva, URL limpia que termina en .jpg: el token es el `src` en base64url (solo [A-Za-z0-9_-]).
// Throttle de 300: el crawler de Meta/WhatsApp usa pocas IP compartidas y repite pedidos (HEAD + GET,
// reintentos); un pedido cacheado cuesta una lectura de disco y la conversion sigue acotada por imagen.
Route::get('/seo/imagen-compartir/{token}.jpg', 'SeoController@imagenCompartirJpg')
	->where('token', '[A-Za-z0-9_-]+')
	->middleware('throttle:300,1,seo-imagen-compartir-jpg')
	->withoutMiddleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class, 'throttle:api']);
Route::get('/seo/sitemap/{commerce_id}', 'SeoController@sitemap')
	->where('commerce_id', '[0-9]+')
	->middleware('throttle:30,1,seo-sitemap')
	->withoutMiddleware('throttle:api');
// Mision tienda-seo-ia: los textos para asistentes de IA (llms.txt y catalogo completo) y el feed de
// Google Merchant Center. Los sirve seo.php como /llms.txt, /llms-full.txt y /feed/google.xml. El
// catalogo y el feed recorren todos los articulos (van cacheados 1 h): throttle mas bajo que `pagina`.
Route::get('/seo/llms/{commerce_id}', 'SeoController@llms')
	->where('commerce_id', '[0-9]+')
	->middleware('throttle:30,1,seo-llms')
	->withoutMiddleware('throttle:api');
Route::get('/seo/llms-full/{commerce_id}', 'SeoController@llmsFull')
	->where('commerce_id', '[0-9]+')
	->middleware('throttle:20,1,seo-llms-full')
	->withoutMiddleware('throttle:api');
Route::get('/seo/feed-google/{commerce_id}', 'SeoController@feedGoogle')
	->where('commerce_id', '[0-9]+')
	->middleware('throttle:20,1,seo-feed-google')
	->withoutMiddleware('throttle:api');

// Nav
Route::get('/articles/names/{commerce_id}',
	'ArticleController@names'
);
// 🔴 `{query}` es texto libre del visitante y puede traer "/" (ej: "nylon/pvc engomado"). Sin el
// where, cada "/" crea un segmento de más y la ruta no matchea: 404 que Laravel ni loguea. Con
// '.+' el regex es voraz y retrocede, así que {commerce_id} (siempre el último) sigue resolviendo
// bien. Sirve con la barra cruda y con %2F (el router decodifica antes de matchear).
Route::get('/articles/search/{query}/{commerce_id}',
	'ArticleController@search'
)->where('query', '.+');
// /register-token y /buyer/search/{query}/{commerce_id} vivian aca, publicas. Se movieron al
// grupo auth:buyer del final. La segunda era la peor fuga de esta API — devolvia la base de
// compradores del comercio con el hash de la contraseña — y estar aca arriba, fuera del bloque
// de auth que estaba comentado, es la razon por la que nadie la habia visto.

// Payment
// 🔴 Publica a proposito: es el punto de entrada del checkout de invitado. El controller ya NO
// abre sesion de cuenta cuando el comprador tiene contraseña (era una toma de cuenta por email):
// ver el docblock de BuyerController@login.
Route::get('/buyer/checkout-captcha', 'BuyerController@checkoutCaptcha')->middleware('throttle:20,1');

Route::post('/buyer', 'BuyerController@store')->middleware('throttle:20,1');

// Checkout: prefill de dirección por email (ruta pública, throttled para mitigar email bombing)
Route::post('/buyer/checkout-address', 'BuyerController@checkoutAddress')->middleware('throttle:20,1');


Route::get('/delivery-day/{commerce_id}', 'DeliveryDayController@get_dias_habilitados');



// Article
Route::get('/articles/{slug}/{commerce_id}',
	'ArticleController@show'
);
Route::get('/articles/similars/{id}/{commerce_id}',
	'ArticleController@similars'
);
// Autopartes de la ficha (mision tienda-mis-vehiculos-y-equivalencias): equivalencias, «sirve para» y
// marca de compatible con el vehiculo elegido. Publica; el {commerce_id} acota la consulta.
Route::get('/articles/autoparts/{id}/{commerce_id}',
	'ArticleController@autoparts'
);
// Las dos secciones de recomendacion de la ficha (mision tienda-ficha-estilo-ml). Misma
// forma que articles/similars: publicas, sin auth, y devuelven {'models': [...]}.
//
// El {commerce_id} scopea la consulta al comercio — en una base compartida es lo unico que
// evita recomendar lo que se vende en el negocio de al lado. Ver RecomendacionesHelper.
Route::get('/articles/tambien-compraron/vistas/{id}/{commerce_id}',
	'ArticleController@tambienCompraronVistas'
);
Route::get('/articles/tambien-compraron/compras/{id}/{commerce_id}',
	'ArticleController@tambienCompraronCompras'
);
Route::get('/articles/set-viewed/{id}',
	'ArticleController@setViewed'
);
Route::get('/articles/questions/answered/{article_id}',
	'ArticleController@questions'
);
// Público (sin auth), pero con throttle para mitigar email bombing / abuso (prompt 355).
Route::post('advises',
	'AdviseController@store'
)->middleware('throttle:10,1');
Route::get('/articles-seleccion-especial/{articles_id}',
	'ArticleController@seleccionEspecial'
);
// Conditions
Route::get('conditions', 
	'ConditionController@index'
);



// Vinoteca
// Bodegas
Route::get('bodegas/{commerce_id}', 
	'BodegaController@index'
);
// Cepas
Route::get('cepas/{commerce_id}', 
	'CepaController@index'
);



// Help
// ⚠️ Queda publica, y hoy responde 500 para un invitado: HelpController@message inserta en
// `messages` con buyer_id null y esa columna es NOT NULL. No se cierra con auth:buyer porque
// components/help/components/Writte.vue:60 se lo ofrece a cualquiera: cerrarla convertiria el 500
// en un 401 y dejaria al invitado sin canal de contacto. Arreglarlo de verdad es una decision de
// producto (o messages.buyer_id pasa a nullable en empresa-api, o el invitado va a
// /mail-to-commerce). Queda anotado en el informe, sin tocar.
Route::post('/help/message',
	'HelpController@message'
);
// /calls/waiting-call y POST /calls se movieron al grupo auth:buyer del final: calls.buyer_id es
// NOT NULL, asi que sin sesion la primera devolvia siempre false y la segunda reventaba en 500.

// PaymentMethods
Route::get('/payment-methods/{commerce_id}',
	'PaymentMethodController@index'
);

// MercadoPago
Route::post('/mercado-pago/preference',
	'MercadoPagoController@preference'
);
// Webhook de Mercado Pago (mision mercado-pago-cobro-demo): Mercado Pago avisa aca que un pago
// cambio. Publica y sin auth porque la llama Mercado Pago, no el comprador; y fuera del grupo web
// para que no la frene el CSRF. No confia en el body: consulta el pago a la API de Mercado Pago con
// la credencial del comercio que viene en `?commerce_id=` (ver MercadoPagoController@webhook).
Route::post('/mercado-pago/webhook',
	'MercadoPagoController@webhook'
);

// Cobro con tarjeta adentro de la tienda con Mercado Pago (mision tienda-cobro-tarjeta, 24/11/2026).
// `montos`: las opciones de cuotas calculadas por el servidor. `pagar`: cobra y, solo con el pago
// aprobado, crea el pedido. Cada una con su propio cubo de throttle.
Route::post('/mercado-pago/tarjeta/montos',
	'MercadoPagoController@montos_de_tarjeta'
)->middleware('throttle:30,1,tarjeta-montos');
Route::post('/mercado-pago/tarjeta/pagar',
	'OrderController@pagar_con_tarjeta'
)->middleware('throttle:10,1,tarjeta-pagar');

// (Se saco `POST /payway/token` el 24/11/2026: recibia numero de tarjeta, vencimiento y CVV crudos en el
// body y nadie la usaba; Payway.vue tokeniza en el navegador y le pega a /payment-card-info.)

// DeliveryZones
Route::get('/delivery-zones/{commerce_id}',
	'DeliveryZoneController@index'
);

// Envíos por correo (Zipnova, misión zipnova-envios). Pública a propósito: el comprador cotiza
// con su código postal desde la ficha del artículo y desde el carrito, antes de identificarse.
// Cada llamada le cuesta al comercio una consulta a Zipnova, por eso lleva throttle propio; en
// modo `cart_id` el controller exige además que el carrito sea de esta sesión. El precio que
// devuelve es informativo: el que se cobra lo re-cotiza el servidor al elegir la opción
// (EnvioCartHelper) y queda en carts.envio_precio.
Route::post('/envios/cotizar',
	'EnvioController@cotizar'
)->middleware('throttle:30,1');


// Buyer Messages
// ->only(): de los metodos REST, BuyerMessageController implementa solo index() y store() (tiene
// ademas delete_current_messages(), que no es REST y Route::resource nunca mapeo). Route::resource
// registraba las 7 rutas, asi que create/show/edit/update/destroy existian y reventaban con
// BadMethodCallException (500) al llamarlas. apiResource tampoco alcanza: saca create y edit pero
// deja show/update/destroy, que tampoco existen.
Route::resource('/buyer-message', 'BuyerMessageController')->only(['index', 'store'])
	->middleware('auth:buyer');


// Tracking de comportamiento de compradores (mision tracking-buyers-tienda).
// Ingesta por LOTES: un request por evento le costaria un pedido al comprador en cada vista.
// Va a proposito ANTES del bloque de auth:sanctum: el visitante anonimo es el caso normal de
// una tienda, no el borde, y el buyer_id lo resuelve el controller desde la sesion cuando la hay.
// Lejos del bloque de /articles/, donde el orden de registro ya sombrea una ruta viva
// (/articles/{slug}/{commerce_id} se come a /articles/set-viewed/{id}, los dos de 3 segmentos).
//
// 🔴 El withoutMiddleware NO es opcional, y sacarlo degrada la navegacion del comprador.
// El grupo `api` ya trae 'throttle:api' (Kernel.php:45), definido en RouteServiceProvider:35-39
// como Limit::perMinute(60)->by(optional($request->user())->id ?? $request->ip()). Ese
// $request->user() usa el guard `web`, que para un comprador es SIEMPRE null, asi que el limite
// termina siendo por IP — y ese cubo de 60 por minuto esta COMPARTIDO con toda la API de la
// tienda: articulos, carrito, categorias, pedidos.
// O sea que sin esta exclusion el tracking (que hace flush cada 5 segundos) le come el cupo al
// comprador, y los 429 no caen en el tracking sino en los requests que si importan. Peor todavia
// con varios compradores detras de un mismo NAT.
// La ruta conserva su propio 'throttle:60,1', que es un cubo aparte: sigue acotada, pero con su
// presupuesto propio y no con el de la navegacion.
Route::post('buyer-tracking/events', 'BuyerTrackingController@store')
	->middleware('throttle:60,1')
	->withoutMiddleware('throttle:api');

// Relé de los eventos del píxel de Meta (misión meta-campanas-agente, E2): el navegador manda ViewContent, AddToCart e
// InitiateCheckout con sendBeacon (text/plain, sin X-XSRF-TOKEN: ver VerifyCsrfToken) y el servidor los reenvía a la API
// de conversiones con el MISMO event_id que el fbq, para que Meta los deduplique. El Purchase NO pasa por acá (422): lo
// manda el servidor con el pedido real. Cubo de 120 por minuto propio, como buyer-tracking.
Route::post('meta/eventos', 'MetaEventosController@store')
	->middleware('throttle:120,1')
	->withoutMiddleware('throttle:api');


/*
|--------------------------------------------------------------------------
| Cuenta del comprador — auth:buyer
|--------------------------------------------------------------------------
|
| 🔴 Este grupo estuvo COMENTADO hasta el 15/8/2026, con `auth:sanctum`. Todo lo de adentro era
| publico: pedidos, mensajes, notificaciones, favoritos, cupones y direcciones dependian de que
| cada controller filtrara por buyerId(), y varios no filtraban.
|
| ⚠️ Y descomentarlo tal cual habria roto la tienda entera, asi que si alguien vuelve a ver
| `auth:sanctum` en este archivo, esta mal. Medido:
|     config('sanctum.guard')       -> ["web"]
|     config('auth.guards.sanctum') -> {"driver":"sanctum","provider":null}  (cae al provider
|                                      default, 'users', que es el COMERCIO)
| El comprador vive en el guard de sesion `buyer` (Auth::guard('buyer'), usado en todo el
| codebase). `auth:sanctum` habria devuelto 401 a todos los compradores, en todas estas rutas.
|
| Tampoco sirve el alias `auth.buyer` comentado en Kernel.php: AuthenticateGuardBuyer no autentica
| nada, solo cambia el provider del guard `web` en runtime.
|
| El middleware correcto es `auth:buyer`.
|
*/
Route::middleware('auth:buyer')->group(function() {
	Route::get('/user', 'BuyerController@getBuyer');

	// Payment Gateway
	Route::post('/payments', 'PaymentController@store');
	Route::get('/customers/cards/{email}', 'CustomerController@cards');

	// Buscador de clientes del vendedor. Ademas de auth:buyer, el controller exige seller_id y
	// resuelve el comercio desde el vendedor y no desde la URL: era la peor fuga de la API y
	// estaba FUERA del bloque comentado, asi que descomentarlo ni la habria tocado.
	// Mismo motivo que articles/search: el texto libre puede traer "/".
	Route::get('/buyer/search/{query}/{commerce_id}', 'BuyerController@search')->where('query', '.+');

	// Configuration
	Route::put('/buyer',
		'BuyerController@update'
	);
	Route::put('/buyer/phone',
		'BuyerController@updatePhone'
	);
	Route::put('/buyer/password',
		'BuyerController@updatePassword'
	);
	Route::put('/buyer/envio-zipcode',
		'BuyerController@updateEnvioZipcode'
	);

	// "Mis direcciones" del comprador (mision formas-envio-direcciones-maps, 19/10/2026). Solo con
	// sesion de cuenta: el invitado manda la direccion entera en el carrito, sin guardarla. Cada una
	// se acota por el buyer_id de la SESION (la de otro comprador es 404), y sin la tabla
	// `buyer_addresses` (ERP viejo) responden 422 `sin_direcciones`. Ver BuyerAddressController.
	Route::get('/buyer/addresses',
		'BuyerAddressController@index'
	);
	Route::post('/buyer/addresses',
		'BuyerAddressController@store'
	);
	Route::put('/buyer/addresses/{id}',
		'BuyerAddressController@update'
	);
	Route::delete('/buyer/addresses/{id}',
		'BuyerAddressController@destroy'
	);

	// "Mis vehiculos" del comprador (mision tienda-mis-vehiculos-y-equivalencias, 10/12/2026). Solo con
	// sesion de cuenta y con autopartes encendida para el comercio del comprador (si no, 422
	// `sin_vehiculos`). Cada vehiculo se acota por el buyer_id de la SESION (el de otro es 404). Ver
	// BuyerVehicleController.
	Route::get('/buyer/vehicles',
		'BuyerVehicleController@index'
	);
	Route::post('/buyer/vehicles',
		'BuyerVehicleController@store'
	);
	Route::put('/buyer/vehicles/{id}',
		'BuyerVehicleController@update'
	);
	Route::delete('/buyer/vehicles/{id}',
		'BuyerVehicleController@destroy'
	);

	// Last Searchs
	Route::get('/last-searchs',
		'LastSearchController@index'
	);

	// Notifications
	Route::get('/notifications',
		'NotificationController@index'
	);
	Route::get('/notifications/unread',
		'NotificationController@unread'
	);
	Route::post('/notifications/mark-as-read',
		'NotificationController@markAsRead'
	);
	Route::post('/register-token',
		'NotificationController@createBinding'
	);

	// Messages
	Route::get('/messages',
		'MessageController@index'
	);
	Route::get('/messages/set-read',
		'MessageController@setRead'
	);
	Route::post('/messages',
		'MessageController@store'
	);

	// Cupons: `GET cupons` y `GET cupons/set-read` se sacaron el 14/10/2026 con la pantalla
	// /cupones de tienda-spa (mision tiendas-demo-y-limpieza-tienda). La tabla queda.

	// Ofertas personalizadas del comprador (mision promocion-personalizada-tienda).
	// Va en auth:buyer y no puede salir de aca: la oferta es de UN cliente del ERP y se
	// resuelve por buyers.comercio_city_client_id de la SESION, nunca por un id de la URL.
	Route::get('/client-offers/{commerce_id}',
		'ClientOfferController@index'
	);

	// Favorites
	Route::get('/favorites',
		'ArticleController@favorites'
	);
	Route::get('/articles/favorite/{article_id}',
		'ArticleController@favorite'
	);

	// Orders
	Route::get('/orders',
		'OrderController@index'
	);

	// Carrito de un pedido ya confirmado. Va aca y no con el resto del carrito: el que la llama
	// es un comprador con cuenta mirando un mensaje viejo (mixins/messages.js:59), nunca un
	// invitado en medio de una compra.
	Route::get('/carts/from-order/{order_id}',
		'CartController@fromOrder'
	);

	// Questions
	Route::get('/questions',
		'QuestionController@index'
	);
	Route::post('/questions',
		'QuestionController@store'
	);

	// Addresses
	Route::post('/addresses',
		'AddressController@store'
	);

	// Calls
	Route::get('/calls/waiting-call',
		'CallController@waitingCall'
	);
	Route::post('/calls',
		'CallController@store'
	);
});


/*
|--------------------------------------------------------------------------
| Rutas del flujo de invitado — publicas a proposito
|--------------------------------------------------------------------------
|
| 🔴 Estas NO pueden llevar auth:buyer y no es un olvido: la tienda permite comprar sin
| registrarse, y estas son justamente las que usa alguien que todavia no tiene identidad. Meterlas
| detras del middleware rompe la compra de invitado, que es el flujo mas usado.
|
| El alcance se acota ADENTRO de cada controller:
|   - las de carrito, por CartOwnershipHelper (la sesion es lo unico que ata un carrito de
|     invitado a quien lo creo);
|   - POST /orders, por pertenencia del carrito y por la identidad de la sesion, ignorando el
|     buyer_id del request salvo que quien pida sea un vendedor.
|
*/

// Cart
Route::get('/carts/last-cart/{commerce_id}',
	'CartController@lastCart'
);
Route::post('/carts',
	'CartController@store'
);
Route::put('/carts',
	'CartController@update'
);
Route::delete('/carts/{cart_id}',
	'CartController@delete'
);
Route::delete('/carts/{cart_id}/items',
	'CartController@remove_item'
);
Route::patch('/carts/{cart_id}/items',
	'CartController@update_item'
);
Route::put('/carts/update-article-amount/{cart_id}',
	'CartController@update_article_amount'
);

// PaymentCardInfo
Route::post('/payment-card-info',
	'PaymentCardInfoController@store'
)->middleware('throttle:30,1');

Route::post('/orders',
	'OrderController@store'
)->middleware('throttle:20,1');

/*
| Estas tres devuelven 200 con payload vacio cuando no hay comprador, A PROPOSITO, y por eso NO
| van en el grupo de arriba: el SPA trata `order === null` y `credit_accounts: []` como estados
| validos, y un 401 le dispararia el manejo de error en medio del checkout. El guard esta adentro
| del controller y ya estaba bien puesto (ver el docblock de OrderController@current).
*/
Route::get('/orders/current/{commerce_id}',
	'OrderController@current'
);
Route::get('/orders/confirmed/{commerce_id}',
	'OrderController@confirmed'
);
Route::get('/credit-accounts', 'CurrentAcountController@getCreditAccounts');

// Cuenta corriente: estas dos ya tenian control de pertenencia real contra
// comercio_city_client_id y devuelven 403. Se dejan como estaban.
Route::get('/current-acount/sale-pdf-token/{sale_id}', 'CurrentAcountController@salePdfToken');
Route::get('/current-acount/{credit_account_id}/{cantidad_movimientos}', 'CurrentAcountController@getMovements');

// Token del link de los PDF de cuenta corriente que abre el comprador (mision pdf-de-venta-publico,
// 10/10/2026): el estado de cuenta y el comprobante de un pago o una nota de credito. empresa-api
// deja de servirlos sin sesion ni token, y el comprador no tiene sesion de empresa. Insertan o
// reusan la fila de `pdf_links` (base compartida; la tabla la crea empresa-api) y devuelven
// {token}, o {token: null} si la base todavia no la tiene. Mismo guard en el controller que las dos
// de arriba, y afuera del grupo auth:buyer como ellas: 403 sin comprador (no el 401 del grupo), y
// 404 si el recurso no es suyo.
//
// Tres segmentos despues de `current-acount` A PROPOSITO: con dos, getMovements (justo arriba, sin
// `where`) se las comeria, porque se registra antes.
Route::get('/current-acount/pdf-token/credit-account/{credit_account_id}', 'CurrentAcountController@creditAccountPdfToken')
	->where('credit_account_id', '[0-9]+');
Route::get('/current-acount/pdf-token/movement/{current_acount_id}', 'CurrentAcountController@currentAcountPdfToken')
	->where('current_acount_id', '[0-9]+');

// Tendencias de busqueda: por diseño muestra terminos de otros visitantes, pero solo devuelve
// articulos, nunca los terminos. Es una vitrina, no un dato de cuenta.
Route::get('/last-searchs/for-search-page/{commerce_id}',
	'LastSearchController@forSearchPage'
);

// `GET cupons/search/{commerce_id}/{code}` (validar un codigo de cupon en el checkout) se saco el
// 14/10/2026 junto con el bloque del cupon de tienda-spa. `carts.cupon_id` y `orders.cupon_id`
// quedan: un pedido viejo con cupon se sigue sumando bien (OrderTotalsHelper::resolveCupon).

// Formulario de contacto. Publico por definicion; throttled por el mismo motivo que /advises
// (api.php mas arriba): manda un mail y sin limite es un vector de spam.
Route::post('/mail-to-commerce', 'MailController@mailToCommerce')->middleware('throttle:10,1');

// Destruir sesión guest tras confirmar pedido (sin requerir autenticación previa).
// 🔴 NO ponerle auth:buyer: mixins/cart.js la llama justo cuando la sesion puede ya no existir, y
// un 401 ahi corta la cadena del checkout antes de que el comprador llegue a la pagina de gracias.
Route::post('/buyer/logout', 'BuyerController@logout');

