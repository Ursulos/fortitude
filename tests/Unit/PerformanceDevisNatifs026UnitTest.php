<?php
declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class PerformanceDevisNatifs026UnitTest extends TestCase
{
    public function test_vues_de_facturation_compilent_et_sans_sortie_non_echappee(): void
    {
        $fichiers = glob(dirname(__DIR__, 2).'/resources/views/devis026/*.blade.php');
        self::assertCount(2, $fichiers);
        foreach ($fichiers as $f) {
            $source = (string) file_get_contents($f);
            self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE), basename($f));
            self::assertStringNotContainsString('{!!', $source, basename($f));
        }
    }

    public function test_integration_021k_est_en_place_dans_le_service_et_la_vue(): void
    {
        $racine = dirname(__DIR__, 2);
        $service = (string) file_get_contents($racine.'/app/Services/PerformanceCommerciale021K.php');
        foreach (['PerformanceDevisNatifs026::integrer', 'PerformanceDevisNatifs026::fusionnerMensuels',
            'I::somme($r->proformas_ht,$r->natifs_ht),$r->objectif_ht', 'I::somme($total,I::somme($r->proformas_ht,$r->natifs_ht))'] as $marqueur) {
            self::assertStringContainsString($marqueur, $service, $marqueur);
        }
        $vue = (string) file_get_contents($racine.'/resources/views/commercial021k/index.blade.php');
        foreach (['dont devis natifs', 'Récurrent mensuel natif', 'Devis natifs :'] as $marqueur) {
            self::assertStringContainsString($marqueur, $vue, $marqueur);
        }
    }

    public function test_scripts_de_livraison_sont_idempotents_et_sauvegardent(): void
    {
        $racine = dirname(__DIR__, 2);
        $nav = (string) file_get_contents($racine.'/apply_nav_026.php');
        self::assertStringContainsString("str_contains(\$contenu, 'factures.devis.index')", $nav);
        self::assertStringContainsString('.fortitude_backups', $nav);
        $edits = (string) file_get_contents($racine.'/apply_edits_026.php');
        self::assertStringContainsString('Déjà appliqué', $edits);
        self::assertStringContainsString('aucun fichier modifié', $edits);
        self::assertStringContainsString('edits026_', $edits);
    }
}
