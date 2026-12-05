<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * Garde-fou appelé par RefreshDatabase avant de vider la base : dans le conteneur Docker,
     * DB_CONNECTION et DB_DATABASE viennent de l'environnement et l'emportent sur phpunit.xml,
     * ce qui ferait tourner les tests sur la base de développement.
     */
    protected function beforeRefreshingDatabase()
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');

        if ($database !== ':memory:' && ! preg_match('/_test(_test_\d+)?$/', $database)) {
            throw new RuntimeException("Tests refusés sur la base « {$database} » : utiliser une base dont le nom finit par _test (ex. docker compose exec -e DB_DATABASE=sigpro_test app php artisan test).");
        }
    }
}
