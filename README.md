<p align="center"><img src="https://res.cloudinary.com/dtfbvvkyp/image/upload/v1566331377/laravel-logolockup-cmyk-red.svg" width="400"></p>

<p align="center">
<a href="https://travis-ci.org/laravel/framework"><img src="https://travis-ci.org/laravel/framework.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://poser.pugx.org/laravel/framework/d/total.svg" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://poser.pugx.org/laravel/framework/v/stable.svg" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://poser.pugx.org/laravel/framework/license.svg" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains over 1500 video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the Laravel [Patreon page](https://patreon.com/taylorotwell).

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Cubet Techno Labs](https://cubettech.com)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[Many](https://www.many.co.uk)**
- **[Webdock, Fast VPS Hosting](https://www.webdock.io/en)**
- **[DevSquad](https://devsquad.com)**
- [UserInsights](https://userinsights.com)
- [Fragrantica](https://www.fragrantica.com)
- [SOFTonSOFA](https://softonsofa.com/)
- [User10](https://user10.com)
- [Soumettre.fr](https://soumettre.fr/)
- [CodeBrisk](https://codebrisk.com)
- [1Forge](https://1forge.com)
- [TECPRESSO](https://tecpresso.co.jp/)
- [Runtime Converter](http://runtimeconverter.com/)
- [WebL'Agence](https://weblagence.com/)
- [Invoice Ninja](https://www.invoiceninja.com)
- [iMi digital](https://www.imi-digital.de/)
- [Earthlink](https://www.earthlink.ro/)
- [Steadfast Collective](https://steadfastcollective.com/)
- [We Are The Robots Inc.](https://watr.mx/)
- [Understand.io](https://www.understand.io/)
- [Abdel Elrafa](https://abdelelrafa.com)
- [Hyper Host](https://hyper.host)
- [Appoly](https://www.appoly.co.uk)
- [OP.GG](https://op.gg)
- [云软科技](http://www.yunruan.ltd/)

## Tests en serie y en paralelo

La suite (`Unit` + `Feature`) corre igual en serie que en paralelo: mismos casos, mismos estados, mismas aserciones.
tienda-api **no tiene migraciones** (el esquema es de empresa-api), así que los tests corren contra una base de testing
ficticia con el esquema y los datos sintéticos del ERP.

### Preparación (una sola vez por base)

1. Una base `tienda_testing_s<N>` (el nombre tiene que cumplir `tienda_testing_s` + número: es la **titular**) con el
   esquema de empresa-api y el comercio de prueba sembrado (`TestingFerreteriaSeeder` + `OnlinePriceTypeSeeder`).
   Nunca una base real.
2. `.env.testing` apuntando a esa titular (`DB_DATABASE=tienda_testing_s<N>`). No se versiona.
3. `composer install` (con el lock; sin `composer update`).

**Sólo se prepara la titular.** Las bases de los workers (`tienda_testing_s<N>_test_1`, `_test_2`…) las crea cada worker
solo, al arrancar, como un clon completo de la titular (tablas, filas y contadores); ya no se precargan a mano.

### Comandos

```bash
# En serie (referencia)
php vendor/bin/phpunit --testsuite=Unit,Feature

# En paralelo, 6 workers (es el máximo por defecto)
php artisan test --parallel --processes=6 --testsuite=Unit,Feature
```

En lucas-pc los dos van con el wrapper de PHP 8.4 y el semáforo de trabajos pesados:
`cc-pesado cc-php 8.4 -d memory_limit=-1 artisan test --parallel --processes=6 --testsuite=Unit,Feature`.

### Cómo se aísla cada worker

Laravel sólo manda a la base del worker a las clases que usan `DatabaseTransactions` y compañía. Las demás (y varias hacen DDL
real: crean, renombran y borran tablas) correrían en la titular compartida y se pisarían entre workers.
`tests/Parallel/WorkerDatabase.php` lo resuelve sin listas de clases:

- Es una extensión de PHPUnit (`phpunit.xml`): una vez por worker clona la titular en `<titular>_test_<token>`.
- `tests/CreatesApplication.php` registra el ruteo: **todo** test, tenga trait o no, corre en la base de su worker.
- En serie, y fuera de un worker de ParaTest, no hace nada.
- Sólo actúa sobre una titular `tienda_testing_s<N>` y sólo crea `<titular>_test_<N>`; cualquier otro nombre corta con un error
  antes de ejecutar SQL. La titular sólo se lee.

### Cantidad de workers

El máximo es **6**. Para usar más, exportá `TEST_PARALLEL_MAX_WORKERS` (entero positivo; vacío, 0 o inválido vale 6):

```bash
TEST_PARALLEL_MAX_WORKERS=8 php artisan test --parallel --processes=8 --testsuite=Unit,Feature
```

Con `--processes` por encima del máximo la corrida falla al arrancar, antes de crear ninguna base, con un mensaje que lo
explica. Cada worker clona la titular al arrancar (unos segundos) y consume memoria: mirá la RAM libre antes de subir workers.

### Qué tener en cuenta

- **Una corrida por titular a la vez.** Nunca dos procesos de phpunit contra la misma titular o contra sus `_test_*`.
- Antes de una corrida completa conviene dejar la titular como el fixture (DROP + CREATE y reimportar): un test que falla puede
  dejar tablas renombradas (`*_escondida_test`) en la titular. Las bases de los workers se recrean solas en cada corrida.
- `--env=testing` ya no hace falta, y tampoco molesta: `phpunit.xml` fija caché y sesión en `array`.
- Las bases de los workers quedan al terminar la corrida y se recrean solas en la siguiente. `--drop-databases` **no** las borra
  con ParaTest 7 (medido: el callback de cierre de Laravel no corre con ese runner). Para limpiar:
  `DROP DATABASE tienda_testing_s<N>_test_<K>` (K = 1…N workers usados).
- Un número de casos igual no prueba cobertura: comparalo con `php vendor/bin/phpunit --list-tests --testsuite=Unit,Feature`
  (nombre y repeticiones) y compará estado y aserciones por caso con la corrida en serie.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
