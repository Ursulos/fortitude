<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CatalogueServices024;
use App\Support\ModulesSocietes022;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class MandatsService024UnitTest extends TestCase
{
    public function test_catalogue_ne_donne_jamais_de_role_local_sensible(): void
    {
        foreach (CatalogueServices024::SERVICES as $code => $service) {
            self::assertNotEmpty($service['roles'], $code);
            foreach ($service['roles'] as $role) {
                self::assertContains($role, ModulesSocietes022::ROLES, "$code : rôle inconnu $role");
                self::assertNotContains($role, ['direction', 'lecteur', 'stock'], "$code : rôle interdit en mandat");
            }
        }
    }

    public function test_catalogue_ne_reference_que_des_modules_existants_et_des_niveaux_valides(): void
    {
        foreach (CatalogueServices024::SERVICES as $code => $service) {
            self::assertNotEmpty($service['modules'], $code);
            foreach ($service['modules'] as $module => $niveau) {
                self::assertArrayHasKey($module, ModulesSocietes022::MODULES, "$code : module inconnu $module");
                self::assertContains($niveau, [CatalogueServices024::LECTURE, CatalogueServices024::ECRITURE], "$code/$module");
            }
        }
    }

    public function test_seul_le_service_comptable_ecrit_dans_la_finance(): void
    {
        $finance = ['facturation', 'fournisseurs', 'tresorerie', 'resultats', 'recouvrement', 'importations'];
        foreach (CatalogueServices024::SERVICES as $code => $service) {
            foreach ($finance as $module) {
                if ($code !== 'comptabilite') {
                    self::assertArrayNotHasKey($module, $service['modules'], "$code ne doit pas toucher $module");
                }
            }
            self::assertArrayNotHasKey('stock', $service['modules'], $code);
        }
    }

    public function test_roles_de_service_seuls_pointent_vers_un_service_qui_les_donne(): void
    {
        foreach (CatalogueServices024::ROLES_SERVICE_SEULS as $role => $service) {
            self::assertContains($role, CatalogueServices024::rolesDeService($service));
        }
        self::assertSame([], CatalogueServices024::rolesDeService('inconnu'));
        self::assertSame([], CatalogueServices024::modules('inconnu'));
    }

    public function test_vue_blade_compile_et_sans_sortie_non_echappee(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/mandats024/index.blade.php');
        self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE));
        self::assertStringNotContainsString('{!!', $source);
    }

    public function test_scripts_de_livraison_sont_idempotents_et_sauvegardent(): void
    {
        $racine = dirname(__DIR__, 2);
        $nav = (string) file_get_contents($racine.'/apply_nav_024.php');
        self::assertStringContainsString("str_contains(\$contenu, 'mandats024.index')", $nav);
        self::assertStringContainsString('.fortitude_backups', $nav);
        $edits = (string) file_get_contents($racine.'/apply_edits_024.php');
        self::assertStringContainsString('Déjà appliqué', $edits);
        self::assertStringContainsString('aucun fichier modifié', $edits);
        self::assertStringContainsString('.fortitude_backups', $edits);
    }
}
