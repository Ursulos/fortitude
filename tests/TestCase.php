<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Garde-fou (livraison 032) : plusieurs suites utilisent RefreshDatabase, qui EFFACE toutes les tables de la base
     * configurée. Aucun test ne démarre si la base n'est pas « fortitude_test » : la base de travail « fortitude » ne peut
     * donc plus être vidée par un lancement accidentel (ex. phpunit ou php artisan test sans fichier de configuration dédié).
     */
    public function createApplication()
    {
        $app = parent::createApplication();
        $connexion = (string) $app['config']->get('database.default');
        $base = (string) $app['config']->get('database.connections.'.$connexion.'.database');
        if ($base !== 'fortitude_test') {
            throw new LogicException(
                "ARRÊT : les tests ne s'exécutent que sur la base « fortitude_test » (base configurée : « {$base} »). "
                .'Lancez-les avec phpunit.xml ou un fichier phpunit.fortitudeXXX.xml.'
            );
        }

        return $app;
    }
}
