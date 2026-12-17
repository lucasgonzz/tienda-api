<?php

namespace App\Http\Controllers;

use App\Article;
use App\Events\ArticleViewedEvent;
use App\Http\Controllers\Helpers\AjustesDeClienteHelper;
use App\Http\Controllers\Helpers\ArticleEquivalenceHelper;
use App\Http\Controllers\Helpers\ArticleHelper;
use App\Http\Controllers\Helpers\CatalogoPorListaHelper;
use App\Http\Controllers\Helpers\ContextoDeComercio;
use App\Http\Controllers\Helpers\HomeHelper;
use App\Http\Controllers\Helpers\SegmentoDeFichaHelper;
use App\Http\Controllers\Helpers\RecomendacionesHelper;
use App\Http\Controllers\Helpers\TagHelper;
use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\Http\Controllers\Helpers\VehicleFitmentHelper;
use App\Http\Controllers\LastSearchController;
use App\PromocionVinoteca;
use App\Question;
use App\Tag;
use App\User;
use App\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class ArticleController extends Controller {
    
    /**
     * La ficha de un articulo (o de una promocion de vinoteca) por slug, o por `~<id>` si el
     * articulo no tiene slug (mision tienda-articulos-sin-slug, 26/11/2026).
     *
     * Orden de resolucion del segmento (PLAN §2.1):
     *   1. Articulo por slug.
     *   2. Promocion de vinoteca por slug online.
     *   3. Si el segmento es `~<id>`: articulo por id del comercio, con la misma restriccion de la
     *      lista del comprador. Nunca se buscan promociones por id.
     *   4. Nada: `{"article": null}` con 200.
     *
     * Catalogo por lista (mision catalogo-por-lista-tienda, 5/10/2026): un articulo que el
     * comprador no puede ver por su lista de precios responde IGUAL que un slug inexistente —
     * `{"article": null}` con 200, que es lo que esta ruta ya devolvia— y no con un 403 ni un 404
     * distinto: un codigo propio le confirmaria a quien prueba links que ese articulo existe.
     *
     * ⚠️ Esta ruta NO pasa por `checkOnline()`, y hoy un articulo offline o inactivo se puede abrir
     * por su slug. Eso es un hallazgo aparte (queda en el informe) y no se arregla acá: el scope
     * que se suma agrega SOLO la restriccion de la lista.
     */
    function show($slug, $commerce_id) {
    	$article = Article::where('slug', $slug)
                            ->where('user_id', $commerce_id)
                            ->visibleParaLaLista($commerce_id)
                            ->withAll()
    						->with(['questions' => function($query) {
                                $query->whereHas('answer')->with('answer');
                            }])
    						->first();

        if ($article) {
            $article = ArticleHelper::checkPriceTypes([$article])[0];
            return response()->json(['article' => $article], 200);
        } else {
            $promo = PromocionVinoteca::where('slug', $slug)
                            ->where('user_id', $commerce_id)
                            ->where('online', 1)
                            ->withAll()
                            ->first();
            /* La ficha de una promo muestra el precio con los ajustes del cliente del comprador,
               igual que la tarjeta de la home (mision descuentos-recargos-por-cliente). */
            if (!is_null($promo)) {
                AjustesDeClienteHelper::aplicar_a_precios_fijos([$promo], $commerce_id);
            }

            /* Paso 3: un articulo sin slug se abre por `~<id>`. Solo si no hubo promo, asi los pasos
               1 y 2 quedan exactamente como antes. */
            if (is_null($promo)) {
                $article = $this->articulo_por_segmento_de_id($slug, $commerce_id);

                if ($article) {
                    $article = ArticleHelper::checkPriceTypes([$article])[0];
                    return response()->json(['article' => $article], 200);
                }
            }

        	return response()->json(['article' => $promo], 200);
        }

    }

    /**
     * Paso 3 de `show`: el articulo del comercio que nombra un segmento `~<id>`, o null.
     *
     * Misma consulta que el paso 1 pero por `id`: del comercio, visible para la lista del comprador
     * (un articulo no habilitado responde igual que uno inexistente), con `withAll()` y las mismas
     * preguntas respondidas. Un borrado logico queda afuera (SoftDeletes del modelo).
     *
     * @param  string  $segmento  El segmento de la URL.
     * @param  int|string  $commerce_id  Comercio de la URL.
     * @return \App\Article|null  null si el segmento no es `~<id>` o no hay articulo visible.
     */
    private function articulo_por_segmento_de_id($segmento, $commerce_id) {
        $article_id = SegmentoDeFichaHelper::id_de_segmento($segmento);

        if (is_null($article_id)) {
            return null;
        }

        return Article::where('id', $article_id)
                        ->where('user_id', $commerce_id)
                        ->visibleParaLaLista($commerce_id)
                        ->withAll()
                        ->with(['questions' => function($query) {
                            $query->whereHas('answer')->with('answer');
                        }])
                        ->first();
    }

    /**
     * Una seleccion de articulos por id ("A-B-C"), en el orden pedido. Un id que no existe deja un
     * `null` en su lugar, desde siempre.
     *
     * Catalogo por lista (mision catalogo-por-lista-tienda): un articulo que el comprador no puede
     * ver por su lista de precios queda IGUAL que uno inexistente, `null` en su posicion. La ruta no
     * trae `commerce_id`, asi que el comercio sale de cada articulo (`user_id`), que lo escribio el
     * ERP y no el navegador. Se decide una vez para toda la seleccion, despues de cargarla (hallazgo
     * B7 de la revision independiente: antes era una consulta por articulo) y sin lista restringida no
     * hace ninguna consulta de mas. Ver `CatalogoPorListaHelper::sin_los_no_visibles()`.
     */
    function seleccionEspecial($articles_id) {
        $articles = [];
        foreach (explode('-', $articles_id) as $article_id) {
            $articles[] = Article::where('id', $article_id)
                                ->withAll()
                                ->first();
        }

        $articles = CatalogoPorListaHelper::sin_los_no_visibles($articles);

        return response()->json(['models' => $articles], 200);
    }

    /** Tope de equivalencias que muestra la ficha. */
    const EQUIVALENTES_MAX = 24;

    /**
     * Autopartes de la ficha (E4): las equivalencias del artículo, «sirve para» y la marca de compatible con el
     * vehículo elegido. Ruta pública; el `{commerce_id}` acota la consulta, como `similars`.
     *
     * Reglas:
     *   - el artículo tiene que ser del comercio y visible para la lista del comprador, con el mismo criterio que
     *     la ficha (`show`); si no, 404 con el mensaje de siempre. Sin autopartes también es 404;
     *   - los equivalentes se hidratan con las MISMAS reglas del catálogo (`checkOnline`, `checkStock`, lista y
     *     precio del comprador): una equivalencia no puede mostrar lo que el catálogo esconde;
     *   - «sirve para» no publica el id del artículo del que se hereda: sólo `inherited: bool`;
     *   - `vehicle_match` es true/false con una selección válida de vehículo (modelo del comercio y año) y null si no.
     *
     * @param  int|string  $article_id
     * @param  int|string  $commerce_id
     * @return \Illuminate\Http\JsonResponse
     */
    function autoparts($article_id, $commerce_id) {
        $not_found = response()->json(['message' => 'No encontramos el artículo.'], 404);
        $shop = ContextoDeComercio::comercio($commerce_id);

        if (!VehicleCompatibilityHelper::autoparts_enabled($shop) || !ctype_digit((string) $article_id)) {
            return $not_found;
        }

        CatalogoPorListaHelper::fijar_el_comercio($commerce_id);

        // Misma visibilidad que la ficha: del comercio y habilitado para la lista del comprador.
        $article = Article::where('id', (int) $article_id)
                            ->where('user_id', $commerce_id)
                            ->visibleParaLaLista($commerce_id)
                            ->first();

        if (is_null($article)) {
            return $not_found;
        }

        $owner_id = (int) $shop->id;
        $share = (bool) ($shop->equivalences_share_vehicles ?? true);

        // Equivalentes visibles, con precios del comprador (molde de RecomendacionesHelper::hidratar).
        $equivalent_ids = ArticleEquivalenceHelper::equivalent_article_ids($owner_id, (int) $article->id);
        $equivalents = [];
        if (count($equivalent_ids) > 0) {
            $equivalents = Article::whereIn('id', $equivalent_ids)
                                ->where('user_id', $owner_id)
                                ->withAll()
                                ->checkOnline()
                                ->checkStock()
                                ->orderBy('id')
                                ->limit(self::EQUIVALENTES_MAX)
                                ->get();
            $equivalents = ArticleHelper::checkPriceTypes($equivalents);
        }

        // «Sirve para»: sin el id del equivalente del que se hereda.
        $fitments = [];
        foreach (VehicleFitmentHelper::article_fitments($owner_id, (int) $article->id, $share) as $fitment) {
            $fitments[] = [
                'brand'       => $fitment['brand'],
                'model'       => $fitment['model'],
                'version'     => $fitment['version'],
                'year_from'   => $fitment['year_from'],
                'year_to'     => $fitment['year_to'],
                'observation' => $fitment['observation'],
                'inherited'   => $fitment['inherited_from_article_id'] !== null,
            ];
        }

        // Marca de compatible con el vehículo elegido, del artículo y de cada equivalente.
        $selection = VehicleCompatibilityHelper::selection(request(), $commerce_id);
        $matching_ids = null;
        if (!is_null($selection) && VehicleCompatibilityHelper::model_exists($owner_id, $selection['model_id'])) {
            $candidate_ids = [(int) $article->id];
            foreach ($equivalents as $equivalent) {
                $candidate_ids[] = (int) $equivalent->id;
            }

            $matching_ids = array_map('intval', VehicleFitmentHelper::apply_to_articles(
                Article::query()->where('articles.user_id', $owner_id)->whereIn('articles.id', $candidate_ids),
                $owner_id, $selection['model_id'], $selection['year'], $selection['version_id'], $selection['share']
            )->pluck('articles.id')->all());
        }

        $equivalents_list = [];
        foreach ($equivalents as $equivalent) {
            $equivalent->setAttribute('vehicle_match', is_null($matching_ids) ? null : in_array((int) $equivalent->id, $matching_ids, true));
            $equivalents_list[] = $equivalent;
        }

        return response()->json([
            'vehicle_match' => is_null($matching_ids) ? null : in_array((int) $article->id, $matching_ids, true),
            'fitments'      => $fitments,
            'equivalents'   => $equivalents_list,
        ], 200);
    }

    /**
     * Cuantos similares por pagina, con 6 de default.
     *
     * 🔴 El default es 6 y NO se cambia: es lo que devolvia este endpoint desde siempre, y un
     * SPA viejo que no manda `per_page` tiene que seguir viendo exactamente lo mismo. El
     * parametro existe porque los "productos relacionados" de la ficha nueva dibujan hasta 3
     * filas de 3 y con 6 articulos nunca pasaban de 2 (mision tienda-ficha-estilo-ml).
     *
     * El techo de 24 no es decorativo: sin el, cualquiera puede pedir `per_page=100000` a un
     * endpoint publico y sin auth que hace `withAll()` — que trae imagenes, descuentos y
     * precios de cada articulo.
     */
    const SIMILARES_POR_PAGINA = 6;
    const SIMILARES_POR_PAGINA_MAX = 24;

    /**
     * Los articulos parecidos a uno (los de su categoria), paginados.
     *
     * Catalogo por lista (mision catalogo-por-lista-tienda, revision independiente B2): el comercio de
     * la restriccion es el de la ruta, no el de la query string (ver
     * `CatalogoPorListaHelper::fijar_el_comercio()`). Esta consulta no filtra por comercio (filtra por
     * la categoria del articulo), asi que si el `{commerce_id}` de la ruta NO es el del articulo se suma
     * ademas la restriccion de la lista del comercio del articulo: de lo contrario, elegir en la URL un
     * comercio sin listas dejaba ver los similares no habilitados. Con la ruta bien armada (el unico
     * caso del SPA) no se suma nada y la consulta es la de siempre.
     *
     * @param  int|string  $article_id
     * @param  int|string|null  $commerce_id  El `{commerce_id}` de la ruta.
     * @return \Illuminate\Http\JsonResponse
     */
    function similars($article_id, $commerce_id = null) {
        CatalogoPorListaHelper::fijar_el_comercio($commerce_id);

        $article = Article::find($article_id);
        if (!is_null($article->sub_category)) {
            $category_id = $article->sub_category->category_id;
            $articles = Article::where('id', '!=', $article_id)
                                ->whereHas('sub_category', function ($q) use ($category_id) {
                                    $q->where('category_id', $category_id);
                                })
                                ->withAll()
                                ->checkOnline()
                                ->checkStock();

            if ((int) $article->user_id !== (int) request()->commerce_id) {
                $articles->visibleParaLaLista($article->user_id);
            }

            $articles = $articles->paginate($this->similaresPorPagina());
            $articles = ArticleHelper::checkPriceTypes($articles);
            return response()->json(['models' => $articles], 200);
        }
        return response()->json(['models' => ['data' => []]], 200);
    }

    /**
     * Lee `per_page` del request y lo deja adentro de [1, SIMILARES_POR_PAGINA_MAX].
     *
     * Cualquier cosa que no sea un numero util —vacio, texto, 0, negativo— cae al default sin
     * hacer ruido: es un parametro opcional de un endpoint publico, no una entrada a validar
     * con un 422.
     *
     * @return int
     */
    private function similaresPorPagina() {
        $pedido = request()->per_page;
        if (!is_numeric($pedido)) {
            return self::SIMILARES_POR_PAGINA;
        }
        $pedido = (int) $pedido;
        if ($pedido < 1) {
            return self::SIMILARES_POR_PAGINA;
        }
        if ($pedido > self::SIMILARES_POR_PAGINA_MAX) {
            return self::SIMILARES_POR_PAGINA_MAX;
        }
        return $pedido;
    }

    /**
     * "Quienes vieron este producto tambien compraron" (mision tienda-ficha-estilo-ml).
     *
     * 🔴 `models` es un ARRAY PLANO, no un paginador: estas secciones son un carrusel de
     * hasta 12 articulos, sin scroll infinito. Es la diferencia con similars(), que si
     * pagina y por eso devuelve `['data' => []]` cuando no tiene nada.
     *
     * 🔴 Sin datos devuelve `{'models': []}` con 200, nunca un 404 ni un error: "este
     * producto todavia no tiene recomendaciones" es un resultado normal —y el mas frecuente
     * de todos— y no una falla. El SPA oculta la seccion cuando el array viene vacio.
     *
     * El `$commerce_id` de la ruta no es decorativo: scopea la consulta al comercio, que en
     * una base compartida es lo unico que evita mostrar lo que se vende en el negocio de al
     * lado. Ver el docblock de RecomendacionesHelper.
     *
     * @param mixed $article_id
     * @param mixed $commerce_id
     * @return \Illuminate\Http\JsonResponse
     */
    function tambienCompraronVistas($article_id, $commerce_id) {
        CatalogoPorListaHelper::fijar_el_comercio($commerce_id);

        $articles = RecomendacionesHelper::vieronTambienCompraron($article_id, $commerce_id);
        return response()->json(['models' => $articles], 200);
    }

    /**
     * "Quienes compraron este producto tambien compraron" (mision tienda-ficha-estilo-ml).
     *
     * Mismo contrato que tambienCompraronVistas(): array plano en `models`, y `[]` con 200
     * cuando no hay nada. Ver el docblock de arriba.
     *
     * @param mixed $article_id
     * @param mixed $commerce_id
     * @return \Illuminate\Http\JsonResponse
     */
    function tambienCompraronCompras($article_id, $commerce_id) {
        CatalogoPorListaHelper::fijar_el_comercio($commerce_id);

        $articles = RecomendacionesHelper::compraronTambienCompraron($article_id, $commerce_id);
        return response()->json(['models' => $articles], 200);
    }

    function setViewed($article_id) {
        $article = Article::find($article_id);
        // event(new ArticleViewedEvent($article, $this->buyerId()));
        return response(null, 200);
    }

    function questions($id) {
        $questions = Question::where('article_id', $id)
                            ->whereHas('answer')
                            ->with('answer')
                            ->get();
        return response()->json(['questions' => $questions], 200);
    }

    /**
     * Los favoritos del comprador logueado (la ruta va en `auth:buyer`).
     *
     * Catalogo por lista (mision catalogo-por-lista-tienda): un favorito que el comprador ya no
     * puede ver por su lista de precios no se lista. La ruta no trae `commerce_id`: el comercio es
     * el del comprador de la SESION (`buyers.user_id`), nunca uno de la URL (ver
     * `CatalogoPorListaHelper::comercio_del_comprador()`). Esta ruta no pasa por `checkOnline()` y no
     * se le suma: se agrega SOLO la restriccion de la lista.
     */
    function favorites() {
        $articles = Article::whereLikedBy($this->buyerId())
                            ->visibleParaLaLista(CatalogoPorListaHelper::comercio_del_comprador())
                            ->withAll()
                            ->with(['questions' => function($query) {
                                $query->whereHas('answer')->with('answer');
                            }])
                            ->paginate(6);
        // $articles = ArticleHelper::setFavorites($articles);
        $articles = ArticleHelper::checkPriceTypes($articles);
        return response()->json(['articles' => $articles], 200);
    }

    /**
     * Marca o desmarca un favorito del comprador logueado (la ruta va en `auth:buyer`).
     *
     * Catalogo por lista (mision catalogo-por-lista-tienda, revision independiente B1): devolvia
     * CUALQUIER articulo por id, asi que un mayorista restringido, enumerando ids, recibia nombre,
     * slug, precios, imagenes y preguntas de articulos que su lista no habilita —y podia marcarlos—.
     * Ahora, como `show()` y `favorites()`, un articulo que su lista no le deja ver responde IGUAL que
     * uno que no existe: `{"article": null}` con 200 y sin tocar nada. El comercio es el del comprador
     * de la SESION, no uno de la URL (ver `CatalogoPorListaHelper::comercio_del_comprador()`).
     *
     * ⚠️ Un id que no existe tambien responde `{"article": null}`: antes era un 500 sobre null.
     *
     * 🔴 HALLAZGO APARTE, y no se toca aca: hoy este metodo NO lo alcanza ningun request. La ruta
     * `GET /articles/favorite/{article_id}` esta registrada DESPUES de `GET /articles/{slug}/{commerce_id}`
     * (routes/api.php), y Laravel atiende por orden de registro: `/articles/favorite/12` lo contesta
     * `show('favorite', 12)` con `{"article": null}`, y el corazon de la ficha (NameHeart.vue) no marca
     * nada en el servidor. Mover la ruta arregla los favoritos y cambia el comportamiento de todas las
     * tiendas, asi que es decision de Lucas; el filtro de arriba ya esta puesto para el dia que se haga.
     */
    function favorite($id) {
        $article = Article::where('id', $id)
                            ->visibleParaLaLista(CatalogoPorListaHelper::comercio_del_comprador())
                            ->with('images')
                            ->with(['questions' => function($query) {
                                $query->whereHas('answer')->with('answer');
                            }])
                            ->first();

        if (is_null($article)) {
            return response()->json(['article' => null], 200);
        }

        $buyer_id = $this->buyerId();
        if (!$article->liked($buyer_id)) {
            $article->like($buyer_id);
            $article->is_favorite = true;
        } else {
            $article->unlike($buyer_id);
            $article->is_favorite = false;
        }
        // dd($article);
        return response()->json(['article' => $article], 200);
    }

    function names($commerce_id) {
        CatalogoPorListaHelper::fijar_el_comercio($commerce_id);

        $commerce = ContextoDeComercio::comercio($commerce_id);
        $names = Article::where('user_id', $commerce_id)
                            ->checkOnline()
                            ->checkStock()
                            ->select('id', 'name', 'slug')
                            ->get();
        $tags = TagHelper::addTagsAndSetId($commerce_id);
        return response()->json(['articles_names' => $names, 'tags' => $tags], 200);
    }

    function search($query, $commerce_id, $save_last_search = true) {
        CatalogoPorListaHelper::fijar_el_comercio($commerce_id);

        $query = str_replace('%20', ' ', $query);
        Log::info('Buscando '.$query);
        $articles = Article::where('user_id', $commerce_id);

        $keywords = explode(' ', $query);

        if (count($keywords) > 1) {

            foreach ($keywords as $keyword) {
                $query = 'name LIKE ?';
                $articles->whereRaw($query, ["%$keyword%"]);
            }
        } else {
            $articles->where(function($q) use ($query) {
                    $q->where('name', 'LIKE', "%$query%")
                        ->orWhere('bar_code', 'LIKE', "%$query%");
                });
        }

        // La búsqueda inmediata y el listado de resultados comparten este filtro.
        $selection = VehicleCompatibilityHelper::selection(request(), $commerce_id);
        VehicleCompatibilityHelper::apply($articles, $commerce_id, $selection);
        $articles = $articles->checkOnline()
                            ->checkStock()
                            ->withAll()
                            // Los artículos con stock van primero.
                            ->stockPrimero()
                            ->paginate(12);
        if ($selection !== null) {
            $articles->appends(request()->only(['vehicle_model_id', 'vehicle_year', 'vehicle_version_id']));
        }

        // $articles = ArticleHelper::setFavorites($articles);
        $articles = ArticleHelper::checkPriceTypes($articles);
        if ($save_last_search) {
            $last_search = $this->saveLastSearch($query);
        } else {
            return $articles;            
        }
        return response()->json(['articles' => $articles, 'last_search' => $last_search], 200);
    }

    function saveLastSearch($query) {
        $last_search = new LastSearchController();
        return $last_search->store($query);
    }
}
