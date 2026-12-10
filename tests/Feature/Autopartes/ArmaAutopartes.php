<?php

namespace Tests\Feature\Autopartes;

use App\Article;
use App\Buyer;
use App\ExtencionEmpresa;
use App\Http\Controllers\Helpers\VehicleCompatibilityHelper;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\ConCachePersistenteDeRecuperacion;
use Tests\Feature\CatalogoPorLista\ArmaCatalogoPorLista;

/**
 * Fixtures de la mision tienda-mis-vehiculos-y-equivalencias (10/12/2026): el escenario de
 * autopartes sobre el esquema que deja la mision 15 de empresa-api (versiones, codigos de referencia,
 * `buyer_vehicles` y `users.equivalences_share_vehicles`).
 *
 * ── El escenario estandar (`armar_autopartes()`) ──────────────────────────────────────────────
 *
 * Arma `armarFerretotal()` (dos listas, la Mayorista restringida) y le suma:
 *   - Catalogo de vehiculos del comercio: Volkswagen/Gol (versiones «1.6 8V» y «1.4»), Fiat/Palio y
 *     Peugeot/Partner (este ultimo sin repuestos).
 *   - Los tres articulos de Ferretotal con el mismo codigo de referencia escrito de tres maneras
 *     («5U0 413 031», «5U0413031», «5U0-413-031»): son equivalentes entre si.
 *       · `sin_marcar`    (A): Gol 2008-2012, todas las versiones.
 *       · `habilitado`    (B): sin vehiculos propios (hereda).
 *       · `deshabilitado` (C): Palio 2000-2005.
 *   - Un articulo `online = 0` con «5U0413031» y un articulo de OTRO comercio con «5U0413031»:
 *     ninguno de los dos puede aparecer como equivalente.
 *
 * La herencia por equivalencias esta encendida (default de `users.equivalences_share_vehicles`).
 *
 * Cada caso corre con su propio comercio: todo se va con `DatabaseTransactions`, salvo en la clase
 * de guarda de esquema, que lo dice en su propio docblock.
 *
 * El proveedor de patentes se simula SIEMPRE con `Http::fake` (`configure_plate_provider()`): la
 * suite no sale a internet.
 */
trait ArmaAutopartes
{
    use ArmaCatalogoPorLista;
    use ConCachePersistenteDeRecuperacion;

    /** @var int Marca Volkswagen del comercio. */
    protected $vw_brand_id;

    /** @var int Modelo Gol. */
    protected $gol_id;

    /** @var int Version «1.6 8V» del Gol. */
    protected $version_16_id;

    /** @var int Version «1.4» del Gol. */
    protected $version_14_id;

    /** @var int Marca Fiat. */
    protected $fiat_brand_id;

    /** @var int Modelo Palio. */
    protected $palio_id;

    /** @var int Marca Peugeot. */
    protected $peugeot_brand_id;

    /** @var int Modelo Partner (sin repuestos). */
    protected $partner_id;

    /** @var \App\Article Articulo online=0 con el codigo del grupo de equivalentes. */
    protected $equivalente_offline;

    /** @var \App\Article Articulo de otro comercio con el codigo del grupo de equivalentes. */
    protected $equivalente_ajeno;

    /**
     * Arma el escenario estandar de autopartes. Ver el docblock del trait.
     *
     * @return void
     */
    protected function armar_autopartes()
    {
        $this->armarFerretotal();
        $this->enable_vehicles($this->comercio);
        $this->armar_catalogo_de_vehiculos($this->comercio);

        // El grupo de equivalentes: el mismo codigo escrito de tres maneras.
        $this->add_code($this->sin_marcar, '5U0 413 031');
        $this->add_code($this->habilitado, '5U0413031');
        $this->add_code($this->deshabilitado, '5U0-413-031');

        $this->add_fitment($this->sin_marcar, $this->gol_id, 2008, 2012);
        $this->add_fitment($this->deshabilitado, $this->palio_id, 2000, 2005);

        $this->equivalente_offline = $this->articulo($this->comercio, [
            'name'   => 'Catalogo Equivalente Offline',
            'online' => 0,
        ]);
        $this->add_code($this->equivalente_offline, '5U0413031');

        $otro_comercio = $this->comercioConTienda();
        $this->equivalente_ajeno = $this->articulo($otro_comercio, ['name' => 'Catalogo Equivalente Ajeno']);
        $this->add_code($this->equivalente_ajeno, '5U0413031');
    }

    /**
     * Carga el catalogo Volkswagen/Gol (con dos versiones), Fiat/Palio y Peugeot/Partner del comercio.
     *
     * @param  \App\User  $shop
     * @return void
     */
    protected function armar_catalogo_de_vehiculos(User $shop)
    {
        $this->vw_brand_id = $this->make_brand($shop, 'Volkswagen');
        $this->gol_id = $this->make_model($shop, $this->vw_brand_id, 'Gol');
        $this->version_16_id = $this->make_version($shop, $this->gol_id, '1.6 8V');
        $this->version_14_id = $this->make_version($shop, $this->gol_id, '1.4');

        $this->fiat_brand_id = $this->make_brand($shop, 'Fiat');
        $this->palio_id = $this->make_model($shop, $this->fiat_brand_id, 'Palio');

        $this->peugeot_brand_id = $this->make_brand($shop, 'Peugeot');
        $this->partner_id = $this->make_model($shop, $this->peugeot_brand_id, 'Partner');
    }

    /**
     * Asocia al comercio la extension `compatibilidad_vehiculos` por el pivote real.
     *
     * @param  \App\User  $shop
     * @return void
     */
    protected function enable_vehicles(User $shop)
    {
        $extension = ExtencionEmpresa::where('slug', 'compatibilidad_vehiculos')->first()
            ?? ExtencionEmpresa::forceCreate([
                'slug' => 'compatibilidad_vehiculos',
                'name' => 'Compatibilidad de vehículos',
            ]);

        $shop->extencions()->syncWithoutDetaching([$extension->id]);
    }

    /**
     * Crea (o reutiliza) una marca de vehiculos con su nombre normalizado.
     *
     * @param  \App\User  $shop
     * @param  string  $name
     * @return int
     */
    protected function make_brand(User $shop, $name)
    {
        $normalized = VehicleCompatibilityHelper::normalizeName($name);

        $existing = DB::table('vehicle_brands')->where('user_id', $shop->id)->where('normalized_name', $normalized)->value('id');

        if ($existing) {
            return (int) $existing;
        }

        return (int) DB::table('vehicle_brands')->insertGetId([
            'user_id'         => $shop->id,
            'name'            => $name,
            'normalized_name' => $normalized,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    /**
     * Crea un modelo de vehiculo dentro de una marca.
     *
     * @param  \App\User  $shop
     * @param  int  $brand_id
     * @param  string  $name
     * @return int
     */
    protected function make_model(User $shop, $brand_id, $name)
    {
        return (int) DB::table('vehicle_models')->insertGetId([
            'user_id'          => $shop->id,
            'vehicle_brand_id' => $brand_id,
            'name'             => $name,
            'normalized_name'  => VehicleCompatibilityHelper::normalizeName($name),
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }

    /**
     * Crea una version (motor) dentro de un modelo.
     *
     * @param  \App\User  $shop
     * @param  int  $model_id
     * @param  string  $name
     * @return int
     */
    protected function make_version(User $shop, $model_id, $name)
    {
        return (int) DB::table('vehicle_versions')->insertGetId([
            'user_id'          => $shop->id,
            'vehicle_model_id' => $model_id,
            'name'             => $name,
            'normalized_name'  => VehicleCompatibilityHelper::normalizeName($name),
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }

    /**
     * Carga una compatibilidad propia de un articulo. Version 0 = sirve para todas las versiones.
     *
     * @param  \App\Article  $article
     * @param  int  $model_id
     * @param  int  $year_from
     * @param  int  $year_to
     * @param  int  $version_id
     * @param  string|null  $observation
     * @return int
     */
    protected function add_fitment(Article $article, $model_id, $year_from, $year_to, $version_id = 0, $observation = null)
    {
        return (int) DB::table('article_vehicle_compatibilities')->insertGetId([
            'user_id'            => $article->user_id,
            'article_id'         => $article->id,
            'vehicle_model_id'   => $model_id,
            'vehicle_version_id' => $version_id,
            'year_from'          => $year_from,
            'year_to'            => $year_to,
            'observation'        => $observation,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);
    }

    /**
     * Carga un codigo de referencia del articulo. El normalizado es el de empresa: minusculas sin
     * espacios ni guiones (`CodigosDeProveedor::normalize_code`).
     *
     * @param  \App\Article  $article
     * @param  string  $code
     * @return int
     */
    protected function add_code(Article $article, $code)
    {
        return (int) DB::table('article_reference_codes')->insertGetId([
            'user_id'         => $article->user_id,
            'article_id'      => $article->id,
            'code'            => $code,
            'normalized_code' => strtolower(preg_replace('/[\s\-]+/', '', $code)),
            'source'          => 'manual',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    /**
     * Enciende o apaga la herencia de vehiculos por equivalencias del comercio.
     *
     * @param  \App\User  $shop
     * @param  bool  $enabled
     * @return void
     */
    protected function set_share_vehicles(User $shop, $enabled)
    {
        DB::table('users')->where('id', $shop->id)->update(['equivalences_share_vehicles' => $enabled ? 1 : 0]);

        \App\Http\Controllers\Helpers\ContextoDeComercio::olvidar();
    }

    /**
     * Habilita el proveedor de patentes con credenciales ficticias y un almacen de cache por prueba.
     * Quien llama tiene que simular la respuesta con `Http::fake` (`fake_plate()`).
     *
     * @return void
     */
    protected function configure_plate_provider()
    {
        $this->preparar_cache_recuperacion();

        config([
            'vehicle_compatibility.plate_provider'     => 'clasificar',
            'vehicle_compatibility.clasificar_api_key' => 'clave-de-fixture',
            'vehicle_compatibility.plate_cache_seconds' => 600,
        ]);
    }

    /**
     * Simula la respuesta del proveedor para patentes concretas. Cada clave es la patente y cada valor
     * `[make, model, year]`, o `null` si el proveedor no la conoce.
     *
     * @param  array  $plates
     * @return void
     */
    protected function fake_plate(array $plates)
    {
        $fakes = [];

        foreach ($plates as $plate => $identity) {
            $fakes['https://api.clasific.ar/v2/vehicles/'.$plate] = is_null($identity)
                ? Http::response(['success' => true, 'found' => false, 'data' => null])
                : Http::response([
                    'success' => true,
                    'found'   => true,
                    'data'    => ['make' => $identity[0], 'model' => $identity[1], 'year' => $identity[2], 'plate' => $plate],
                ]);
        }

        Http::fake($fakes);
    }

    /**
     * Un comprador CON CUENTA del comercio (tiene contrasena) y sin cliente del ERP.
     *
     * @param  \App\User  $shop
     * @return \App\Buyer
     */
    protected function comprador_con_cuenta(User $shop)
    {
        return $this->compradorSinCliente($shop);
    }

    /**
     * La ficha que deja un checkout de invitado: sin contrasena ni `provider_id`.
     *
     * @param  \App\User  $shop
     * @return \App\Buyer
     */
    protected function ficha_de_invitado(User $shop)
    {
        return Buyer::create([
            'name'    => 'Invitado Autopartes Test',
            'email'   => 'invitado-autopartes-'.Str::random(8).'@test.local',
            'phone'   => '3511234567',
            'user_id' => $shop->id,
        ]);
    }

    /**
     * Guarda un vehiculo del comprador directo en la base (sin pasar por el endpoint).
     *
     * @param  \App\Buyer  $buyer
     * @param  array  $attributes  Pisan los valores por defecto (Gol 2010 del catalogo).
     * @return int  El id de la fila.
     */
    protected function saved_vehicle(Buyer $buyer, array $attributes = [])
    {
        return (int) DB::table('buyer_vehicles')->insertGetId(array_merge([
            'user_id'            => $buyer->user_id,
            'buyer_id'           => $buyer->id,
            'vehicle_brand_id'   => $this->vw_brand_id,
            'vehicle_model_id'   => $this->gol_id,
            'vehicle_version_id' => null,
            'brand_text'         => 'Volkswagen',
            'model_text'         => 'Gol',
            'version_text'       => null,
            'year'               => 2010,
            'plate'              => null,
            'alias'              => null,
            'is_default'         => 0,
            'created_at'         => now(),
            'updated_at'         => now(),
        ], $attributes));
    }

    /**
     * Las memorias estaticas que el camino de autopartes consulta, para que un caso no herede el
     * estado de otro.
     *
     * @return void
     */
    protected function olvidar_las_memorias_de_autopartes()
    {
        $this->olvidarLasMemorias();

        \App\Http\Controllers\Helpers\ContextoDeComercio::olvidar();

        // Guarda de clase: antes de la implementacion el helper no existe y cada caso tiene que fallar
        // por su propio motivo (ruta, clase del helper bajo prueba) y no todos por este setUp.
        if (class_exists(\App\Http\Controllers\Helpers\AutopartsSchemaHelper::class)) {
            \App\Http\Controllers\Helpers\AutopartsSchemaHelper::forget();
        }
    }
}
