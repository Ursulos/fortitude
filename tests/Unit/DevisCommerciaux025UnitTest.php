<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Models\DevisCommercial025;
use App\Support\CalculDevis025 as C;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class DevisCommerciaux025UnitTest extends TestCase
{
    public function test_ligne_calcule_remise_et_tva_en_decimal_exact(): void
    {
        self::assertSame(['ht' => '270.00', 'tva' => '54.00'], C::ligne('3', '100.00', '10', '0.2000'));
        self::assertSame(['ht' => '99.99', 'tva' => '20.00'], C::ligne('3', '33.33', '0', '0.2000'));
        self::assertSame(['ht' => '0.00', 'tva' => '0.00'], C::ligne('5', '40.00', '100', '0.2000'), 'remise de 100 %');
        self::assertSame(['ht' => '12.50', 'tva' => '0.00'], C::ligne('0.50', '25.00', '0', '0'), 'quantité décimale, sans TVA');
    }

    public function test_arrondis_au_demi_superieur_au_centime(): void
    {
        self::assertSame('0.03', C::ligne('1', '0.05', '50', '0')['ht'], '0,025 → 0,03');
        self::assertSame('66.66', C::ligne('3', '33.33', '33.33', '0')['ht']);
        self::assertSame('0.02', C::ligne('1', '0.03', '0', '0.5000')['tva'], '0,015 → 0,02');
        self::assertSame('0.01', C::ligne('1', '0.07', '0', '0.2000')['tva'], '0,014 → 0,01');
    }

    public function test_totaux_somment_les_lignes_arrondies(): void
    {
        $t = C::totaux([['ht' => '180000.00', 'tva' => '36000.00'], ['ht' => '30000.00', 'tva' => '6000.00']]);
        self::assertSame(['ht' => '210000.00', 'tva' => '42000.00', 'ttc' => '252000.00'], $t);
        self::assertSame(['ht' => '0.00', 'tva' => '0.00', 'ttc' => '0.00'], C::totaux([]));
        $cumul = C::totaux(array_fill(0, 3, ['ht' => '0.10', 'tva' => '0.02']));
        self::assertSame('0.30', $cumul['ht'], 'pas de dérive de flottant');
    }

    public function test_montant_par_periode_ramene_chaque_ligne_recurrente_a_la_periode_du_contrat(): void
    {
        $l = [
            ['frequence' => 'mensuel', 'total_ht' => '30000.00'],
            ['frequence' => 'annuel', 'total_ht' => '120000.00'],
            ['frequence' => 'ponctuel', 'total_ht' => '50000.00'],
        ];
        self::assertSame('40000.00', C::montantParPeriode($l, 'mensuel'));
        self::assertSame('120000.00', C::montantParPeriode($l, 'trimestriel'));
        self::assertSame('240000.00', C::montantParPeriode($l, 'semestriel'));
        self::assertSame('480000.00', C::montantParPeriode($l, 'annuel'));
        self::assertSame('8.33', C::montantParPeriode([['frequence' => 'annuel', 'total_ht' => '100.00']], 'mensuel'));
        self::assertSame('25.00', C::montantParPeriode([['frequence' => 'annuel', 'total_ht' => '100.00']], 'trimestriel'));
        self::assertSame('0.00', C::montantParPeriode([['frequence' => 'ponctuel', 'total_ht' => '10.00']], 'mensuel'));
    }

    public function test_periodicite_inconnue_est_refusee(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        C::montantParPeriode([], 'hebdomadaire');
    }

    public function test_ponctuel_recurrent_et_periodicite_suggeree(): void
    {
        $l = [['frequence' => 'mensuel', 'total_ht' => '10.00'], ['frequence' => 'mensuel', 'total_ht' => '5.00'],
            ['frequence' => 'annuel', 'total_ht' => '100.00'], ['frequence' => 'ponctuel', 'total_ht' => '7.50']];
        self::assertSame('7.50', C::totalPonctuel($l));
        self::assertTrue(C::aRecurrent($l));
        self::assertSame('mensuel', C::periodiciteSuggeree($l));
        $seul = [['frequence' => 'ponctuel', 'total_ht' => '1.00']];
        self::assertFalse(C::aRecurrent($seul));
        self::assertSame('mensuel', C::periodiciteSuggeree($seul));
        self::assertSame('annuel', C::periodiciteSuggeree([['frequence' => 'annuel', 'total_ht' => '1.00']]));
    }

    public function test_statut_effectif_deduit_lexpiration_sans_ecriture(): void
    {
        $d = new DevisCommercial025();
        $d->statut = 'envoye';
        $d->date_validite = '2026-11-02';
        self::assertSame('expire', $d->statutEffectif('2026-11-03'));
        self::assertSame('envoye', $d->statutEffectif('2026-11-02'), 'valable jusqu’au dernier jour inclus');
        self::assertSame('envoye', $d->statutEffectif('2026-10-01'));
        foreach (['brouillon', 'accepte', 'refuse', 'annule'] as $s) {
            $d->statut = $s;
            self::assertSame($s, $d->statutEffectif('2099-01-01'), $s);
        }
    }

    public function test_vues_compilent_et_nont_aucune_sortie_non_echappee(): void
    {
        $dossier = dirname(__DIR__, 2).'/resources/views/devis025';
        $fichiers = glob($dossier.'/*.blade.php');
        self::assertCount(7, $fichiers);
        foreach ($fichiers as $f) {
            $source = (string) file_get_contents($f);
            self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE), basename($f));
            self::assertStringNotContainsString('{!!', $source, basename($f));
        }
    }

    public function test_scripts_de_livraison_sont_idempotents_et_sauvegardent(): void
    {
        $racine = dirname(__DIR__, 2);
        $nav = (string) file_get_contents($racine.'/apply_nav_025.php');
        self::assertStringContainsString("str_contains(\$contenu, 'commercial.devis.index')", $nav);
        self::assertStringContainsString('.fortitude_backups', $nav);
        $edits = (string) file_get_contents($racine.'/apply_edits_025.php');
        self::assertStringContainsString('Déjà appliqué', $edits);
        self::assertStringContainsString('aucun fichier modifié', $edits);
    }
}
