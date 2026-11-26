<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Tests\Fakes\EntornoSinCredenciales;
use Tests\Parallel\WorkerDatabase;

trait CreatesApplication
{
    /**
     * Creates the application.
     *
     * 🔴 Antes de arrancar la aplicación se neutralizan las credenciales reales de servicios externos (ver
     * `EntornoSinCredenciales`): el `.env.testing` de cada slot es una copia del `.env` de desarrollo de Lucas, y hay
     * tests que borran variables del entorno al terminar, así que se reaplica en CADA arranque y no una vez en
     * `phpunit.xml`.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        // 🔴 Si el test anterior dejó exportada la base de su worker al entorno (`WorkerDatabase::route_test_case()`) y su `tearDown` no
        // llegó a restaurarla, se restaura ANTES de arrancar: ninguna aplicación ni proceso hijo hereda la base del test anterior.
        WorkerDatabase::restore_environment();

        EntornoSinCredenciales::aplicar();

        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        // 🔴 En paralelo, TODO test (tenga o no trait de base) corre en la base de su worker, no en la titular compartida.
        // Se registra en cada aplicación porque hay una por test. En serie el callback no corre. Ver `WorkerDatabase`.
        WorkerDatabase::register();

        return $app;
    }
}
