<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SeriesHolding020JB;
use PHPUnit\Framework\TestCase;

final class HoldingGraphiques020JBTest extends TestCase
{
    private static function rapport(): array
    {
        return [
            'mensuel' => [
                ['mois' => 1, 'facture_n' => '120000.33', 'facture_n1' => '100000.12'],
                ['mois' => 12, 'facture_n' => '0.00', 'facture_n1' => '11.59'],
            ],
            'societes' => [
                ['nom' => 'AEGIS', 'annuel' => [2026 => ['facture_ttc' => '99000.77']]],
                ['nom' => 'AURION', 'annuel' => [2026 => ['facture_ttc' => '21000.56']]],
            ],
            'total' => ['situation' => [
                'tranche_0_30' => '4200.00',
                'tranche_31_60' => '1300.21',
                'tranche_plus_60' => '500.67',
            ]],
        ];
    }

    public function test_les_series_mensuelles_sont_produites_et_precises(): void
    {
        $resultat = SeriesHolding020JB::depuisRapport(self::rapport(), 2026);
        self::assertSame([
            ['label' => '01', 'values' => ['120000.33', '100000.12']],
            ['label' => '12', 'values' => ['0.00', '11.59']],
        ], $resultat['mensuelHolding020j']);
    }

    public function test_les_series_par_societe_sont_derivees_du_rapport(): void
    {
        $resultat = SeriesHolding020JB::depuisRapport(self::rapport(), 2026);
        self::assertSame([
            ['label' => 'AEGIS', 'values' => ['99000.77']],
            ['label' => 'AURION', 'values' => ['21000.56']],
        ], $resultat['societesHolding020j']);
    }

    public function test_les_tranches_d_age_conservent_les_montants(): void
    {
        $resultat = SeriesHolding020JB::depuisRapport(self::rapport(), 2026);
        self::assertSame([
            ['label' => '0–30 j', 'values' => ['4200.00']],
            ['label' => '31–60 j', 'values' => ['1300.21']],
            ['label' => '+60 j', 'values' => ['500.67']],
        ], $resultat['retardsHolding020j']);
    }

    public function test_la_serie_est_vide_sans_lignes_mensuelles_ni_societes(): void
    {
        $rapport = self::rapport();
        $rapport['mensuel'] = [];
        $rapport['societes'] = [];
        $resultat = SeriesHolding020JB::depuisRapport($rapport, 2026);
        self::assertSame([], $resultat['mensuelHolding020j']);
        self::assertSame([], $resultat['societesHolding020j']);
        self::assertCount(3, $resultat['retardsHolding020j']);
    }

    public function test_le_controleur_transmet_les_series_a_blade(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/app/Http/Controllers/HoldingController.php');
        self::assertStringContainsString('SeriesHolding020JB::depuisRapport($rapport, $annee)', $source);
        self::assertStringContainsString("array_merge(compact('rapport', 'annee'), $".'series)', $source);
    }

    public function test_la_vue_n_initialise_plus_les_trois_series(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/holding/index.blade.php');
        self::assertStringNotContainsString('$mensuelHolding020j =', $source);
        self::assertStringNotContainsString('$societesHolding020j =', $source);
        self::assertStringNotContainsString('$retardsHolding020j =', $source);
        foreach (['mensuelHolding020j', 'societesHolding020j', 'retardsHolding020j'] as $nom) {
            self::assertStringContainsString('json_encode($'.$nom, $source);
        }
        self::assertSame(5, substr_count($source, 'holding-accordion-020i'));
    }

    public function test_pas_de_nouvelle_requete_ni_dependance_exterieure(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/SeriesHolding020JB.php');
        self::assertStringNotContainsString('DB::', $source);
        self::assertStringNotContainsString('Http::', $source);
        self::assertStringNotContainsString('Cache::', $source);
    }
}
