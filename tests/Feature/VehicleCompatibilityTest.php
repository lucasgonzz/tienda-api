<?php

namespace Tests\Feature;

use App\Article;
use App\ExtencionEmpresa;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\ConCachePersistenteDeRecuperacion;
use Tests\Feature\CatalogoPorLista\ArmaCatalogoPorLista;
use Tests\TestCase;

/** Contrato de lectura contra el catálogo que escribe empresa-api. */
class VehicleCompatibilityTest extends TestCase
{
    use ArmaCatalogoPorLista, ConCachePersistenteDeRecuperacion, DatabaseTransactions;

    /** La tienda común conserva sus listados, incluso si recibe un filtro vehicular. */
    public function test_disabled_shop_ignores_vehicle_arguments(): void
    {
        $shop = $this->comercioConTienda();
        $article = $this->articulo($shop);
        $this->getJson("/api/commerce/{$shop->id}")->assertOk()
            ->assertJsonPath('commerce.vehicle_compatibility', false)
            ->assertJsonPath('commerce.vehicle_plate_lookup', false);
        $this->getJson("/api/vehicle-compatibility/{$shop->id}")->assertNotFound();
        $this->postJson("/api/vehicle-compatibility/{$shop->id}/plate", ['plate' => 'ZZ000ZZ'])->assertNotFound();
        $this->getJson("/api/articles/featured-last-uploads/{$shop->id}?page=1&vehicle_model_id=999&vehicle_year=2012")
            ->assertOk()->assertJsonPath('articles.data.0.id', $article->id)
            ->assertJsonStructure(['featured', 'in_offer', 'combos']);
    }

    /** Sólo se ofrecen vehículos con repuestos visibles y rango conocido para el comprador. */
    public function test_options_only_include_visible_articles_from_this_shop(): void
    {
        $this->armarFerretotal();
        $this->enableVehicles($this->comercio);
        $this->comoComprador($this->compradorConLista($this->comercio, $this->mayorista->id));
        [$brand, $model] = $this->vehicle($this->comercio, 'Ford', 'Focus');
        [, $hidden_model] = $this->vehicle($this->comercio, 'Toyota', 'Corolla');
        [$other_brand, $other_model] = $this->vehicle($this->comercioConTienda(), 'Honda', 'Civic');
        [, $empty_model] = $this->vehicle($this->comercio, 'Ford', 'Fiesta');
        $this->fit($this->habilitado, $model, 2012, 2013);
        $this->fit($this->sin_marcar, $model, 2010, 2012);
        $this->fit($this->deshabilitado, $hidden_model, 2012, 2014);
        $this->fit($this->articulo($this->comercio, ['online' => 0]), $empty_model, 2012, 2013);
        $this->fit($this->habilitado, $other_model, 2012, 2012);
        $url = "/api/vehicle-compatibility/{$this->comercio->id}";

        $this->getJson($url)->assertOk()->assertExactJson(['brands' => [['id' => $brand, 'name' => 'Ford']]]);
        $this->getJson("$url?brand_id=$brand")->assertOk()->assertExactJson([
            'models' => [['id' => $model, 'name' => 'Focus']],
        ]);
        $this->getJson("$url?brand_id=$brand&model_id=$model")->assertOk()->assertExactJson(['years' => [2013, 2012]]);
        $this->getJson("$url?brand_id=$other_brand&model_id=$other_model")->assertOk()->assertExactJson(['years' => []]);
        $this->getJson("$url?model_id=$model")->assertUnprocessable();
    }

    /** El filtro se aplica antes de paginar y no duplica artículos de rangos superpuestos. */
    public function test_all_product_lists_apply_vehicle_filter_before_paginating(): void
    {
        $this->armarFerretotal();
        $shop = $this->comercio;
        $this->enableVehicles($shop);
        [, $model] = $this->vehicle($shop, 'Ford', 'Focus');
        $this->fit($this->habilitado, $model, 2012, 2015);
        $this->fit($this->habilitado, $model, 2009, 2012);
        $this->fit($this->sin_marcar, $model, 2013, 2015);
        $offline = $this->articulo($shop, ['name' => 'Catalogo oculto', 'online' => 0]);
        $this->fit($offline, $model, 2012, 2012);

        $urls = [
            "/api/articles/featured-last-uploads/{$shop->id}",
            "/api/articles/from-category/{$this->herramientas->id}/0/0/0/a-z/{$shop->id}",
            "/api/articles/from-brand/{$this->marca_habilitada}/a-z/{$shop->id}",
            "/api/articles/search/Catalogo/{$shop->id}",
        ];
        $filter = "vehicle_model_id=$model&vehicle_year=2012";

        foreach ($urls as $url) {
            $this->getJson("$url?page=1&$filter")->assertOk()
                ->assertJsonCount(1, 'articles.data')
                ->assertJsonPath('articles.data.0.id', $this->habilitado->id);
        }

        for ($index = 1; $index <= 12; $index++) {
            $next = $this->articulo($shop, ['name' => "Catalogo visible $index", 'brand_id' => $this->marca_habilitada]);
            $this->fit($next, $model, 2012, 2012);
        }

        $url = $urls[2];
        $first_page = $this->getJson("$url?page=1&$filter")->assertOk()->assertJsonCount(12, 'articles.data');
        $second_page = $this->getJson("$url?page=2&$filter")->assertOk()->assertJsonCount(1, 'articles.data');
        $this->assertNotContains($second_page->json('articles.data.0.id'), array_column($first_page->json('articles.data'), 'id'));
    }

    /** Una patente devuelve los nombres canónicos de la tienda y reutiliza el resultado técnico. */
    public function test_plate_normalizes_names_and_caches_classification(): void
    {
        $shop = $this->comercioConTienda();
        $this->enableVehicles($shop);
        [$brand, $model] = $this->vehicle($shop, 'Fórd', 'Fócus');
        $this->fit($this->articulo($shop), $model, 2012, 2012);
        $this->getJson("/api/commerce/{$shop->id}")->assertOk()
            ->assertJsonPath('commerce.vehicle_compatibility', true)
            ->assertJsonPath('commerce.vehicle_plate_lookup', false);
        $url = "/api/vehicle-compatibility/{$shop->id}/plate";
        $this->postJson($url, ['plate' => 'ZZ000ZZ'])->assertNotFound();
        $this->configureProvider();
        Http::fake(['https://api.clasific.ar/v2/vehicles/ZZ000ZZ' => Http::response([
            'success' => true,
            'found' => true,
            'data' => ['make' => 'FORD', 'model' => 'Focus 2.0', 'year' => 2012, 'plate' => 'ZZ000ZZ'],
        ])]);

        $this->getJson("/api/commerce/{$shop->id}")->assertOk()->assertJsonPath('commerce.vehicle_plate_lookup', true);
        foreach (['zz 000 zz', 'ZZ000ZZ'] as $plate) {
            $this->postJson($url, ['plate' => $plate])->assertOk()->assertExactJson([
                'vehicle' => ['brand_id' => $brand, 'brand' => 'Fórd', 'model_id' => $model, 'model' => 'Fócus', 'year' => 2012],
            ]);
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://api.clasific.ar/v2/vehicles/ZZ000ZZ'
            && $request->hasHeader('X-API-Key', 'clave-de-fixture'));
    }

    /** Una ausencia confirmada se guarda y el fallo transitorio se puede reintentar. */
    public function test_plate_errors_keep_manual_search_and_only_cache_confirmed_misses(): void
    {
        $shop = $this->comercioConTienda();
        $this->enableVehicles($shop);
        $this->configureProvider();
        Http::fake([
            'https://api.clasific.ar/v2/vehicles/ZZ010ZZ' => Http::sequence()->pushStatus(503)
                ->push(['success' => true, 'found' => false, 'data' => null]),
        ]);
        $url = "/api/vehicle-compatibility/{$shop->id}/plate";

        $this->postJson($url, ['plate' => 'inválida'])->assertUnprocessable();
        $this->postJson($url, ['plate' => 'ZZ010ZZ'])->assertStatus(503)->assertJsonStructure(['message']);
        $this->postJson($url, ['plate' => 'ZZ010ZZ'])->assertNotFound()->assertJsonStructure(['message']);
        $this->postJson($url, ['plate' => 'ZZ010ZZ'])->assertNotFound()->assertJsonStructure(['message']);
        Http::assertSentCount(2);
    }

    /** El límite es por IP y no consume el proveedor después de agotar los intentos. */
    public function test_plate_requests_are_limited_by_ip(): void
    {
        $shop = $this->comercioConTienda();
        $this->enableVehicles($shop);
        $this->configureProvider();
        config(['vehicle_compatibility.plate_requests_per_minute' => 2]);
        Http::fake(['https://api.clasific.ar/v2/vehicles/*' => Http::response(['success' => true, 'found' => false])]);
        $url = "/api/vehicle-compatibility/{$shop->id}/plate";

        $this->postJson($url, ['plate' => 'ZZ011ZZ'])->assertNotFound();
        $this->postJson($url, ['plate' => 'ZZ012ZZ'])->assertNotFound();
        $this->postJson($url, ['plate' => 'ZZ013ZZ'])->assertStatus(429)->assertHeader('Retry-After');
        Http::assertSentCount(2);
    }

    /** Con FileStore, otra admisión de la misma IP recibe 429 hasta que se libera el candado. */
    public function test_plate_admission_serializes_requests_on_file_cache(): void
    {
        $shop = $this->comercioConTienda();
        $this->enableVehicles($shop);
        $this->configureProvider();
        $directory = storage_path('framework/testing/vehicle-admission-'.Str::uuid());
        config([
            'cache.limiter' => 'plate_admission_test',
            'cache.stores.plate_admission_test' => ['driver' => 'file', 'path' => $directory],
            'vehicle_compatibility.plate_requests_per_minute' => 1,
        ]);
        $ip = '192.0.2.10';
        $this->withServerVariables(['REMOTE_ADDR' => $ip]);
        $rate_key = 'vehicle-plate-ip:'.hash('sha256', $ip).':admission';
        $store = Cache::store('plate_admission_test')->getStore();
        $lock = $store->lock($rate_key, 30);
        $url = "/api/vehicle-compatibility/{$shop->id}/plate";
        Http::fake(['https://api.clasific.ar/v2/vehicles/*' => function () use ($store, $rate_key) {
            $this->assertTrue($store->lock($rate_key, 5)->get(fn () => true));
            return Http::response(['success' => true, 'found' => false]);
        }]);

        try {
            $this->assertTrue($lock->get());
            $this->postJson($url, ['plate' => 'ZZ021ZZ'])->assertStatus(429)->assertHeader('Retry-After', '1');
            Http::assertNothingSent();
            $lock->release();

            $this->postJson($url, ['plate' => 'ZZ022ZZ'])->assertNotFound();
            $this->postJson($url, ['plate' => 'ZZ023ZZ'])->assertStatus(429)->assertHeader('Retry-After');
            Http::assertSentCount(1);
        } finally {
            $lock->release();
            File::deleteDirectory($directory);
        }
    }

    /** Tanto array como null deben conservar el límite al reconstruir los almacenes. */
    public function test_plate_limits_survive_volatile_cache_stores(): void
    {
        $shop = $this->comercioConTienda();
        $this->enableVehicles($shop);
        $this->configureProvider();
        config(['vehicle_compatibility.plate_requests_per_minute' => 1]);
        Http::fake(['https://api.clasific.ar/v2/vehicles/*' => Http::response(['success' => true, 'found' => false])]);
        $url = "/api/vehicle-compatibility/{$shop->id}/plate";

        foreach (['array' => 20, 'null' => 30] as $store => $suffix) {
            config(['cache.limiter' => $store]);
            $this->withServerVariables(['REMOTE_ADDR' => "192.0.2.$suffix"]);
            $this->postJson($url, ['plate' => "ZZ0{$suffix}ZZ"])->assertNotFound();

            // Emular otro proceso sin el estado en memoria de la solicitud anterior.
            Cache::forgetDriver($store);
            Cache::forgetDriver('password_reset');
            $this->postJson($url, ['plate' => 'ZZ099ZZ'])->assertStatus(429)->assertHeader('Retry-After');
        }

        Http::assertSentCount(2);
    }

    /** Asocia la extensión al comercio ficticio mediante el pivote real. */
    private function enableVehicles(User $shop): void
    {
        $extension = ExtencionEmpresa::where('slug', 'compatibilidad_vehiculos')->first()
            ?? ExtencionEmpresa::forceCreate([
                'slug' => 'compatibilidad_vehiculos',
                'name' => 'Compatibilidad de vehículos',
            ]);
        $shop->extencions()->syncWithoutDetaching([$extension->id]);
    }

    /**
     * Escribe filas usando las columnas del esquema de empresa-api.
     *
     * @return array{int, int} Identificadores de marca y modelo.
     */
    private function vehicle(User $shop, string $brand, string $model): array
    {
        $normalized_brand = strtolower(\Illuminate\Support\Str::ascii($brand));
        $brand_id = DB::table('vehicle_brands')->where('user_id', $shop->id)->where('normalized_name', $normalized_brand)->value('id')
            ?? DB::table('vehicle_brands')->insertGetId([
                'user_id' => $shop->id,
                'name' => $brand,
                'normalized_name' => $normalized_brand,
            ]);
        $model_id = DB::table('vehicle_models')->insertGetId([
            'user_id' => $shop->id,
            'vehicle_brand_id' => $brand_id,
            'name' => $model,
            'normalized_name' => strtolower(\Illuminate\Support\Str::ascii($model)),
        ]);

        return [$brand_id, $model_id];
    }

    /** Registra un intervalo compatible para el artículo. */
    private function fit(Article $article, int $model, int $first_year, int $last_year): void
    {
        DB::table('article_vehicle_compatibilities')->insert([
            'user_id' => $article->user_id,
            'article_id' => $article->id,
            'vehicle_model_id' => $model,
            'year_from' => $first_year,
            'year_to' => $last_year,
        ]);
    }

    /** Habilita el adaptador sólo con credenciales ficticias y un almacén por prueba. */
    private function configureProvider(): void
    {
        // Cada escenario aísla el almacenamiento persistente de los topes.
        $this->preparar_cache_recuperacion();
        config([
            'vehicle_compatibility.plate_provider' => 'clasificar',
            'vehicle_compatibility.clasificar_api_key' => 'clave-de-fixture',
            'vehicle_compatibility.plate_cache_seconds' => 600,
        ]);
    }
}
