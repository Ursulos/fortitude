<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\RelancesDevis027;
use App\Support\CalculTranche027 as T;
use Brick\Math\BigDecimal;
use Tests\TestCase;

final class TranchesEtRelances027UnitTest extends TestCase
{
    public function test_acompte_en_pourcentage_arrondi_au_centime_demi_superieur(): void
    {
        self::assertSame('69000.00', T::htDepuisPourcentage('230000.00', '30'));
        self::assertSame('33.33', T::htDepuisPourcentage('100.00', '33.33'));
        self::assertSame('0.03', T::htDepuisPourcentage('0.05', '50'), '0,025 → 0,03');
        self::assertSame('125.00', T::htDepuisPourcentage('999.99', '12.5'), '124,99875 → 125,00');
    }

    public function test_tva_de_tranche_repartie_sur_le_cumul(): void
    {
        self::assertSame('10800.00', T::tva('230000.00', '36000.00', '69000.00', '0.00'));
        self::assertSame('25200.00', T::tva('230000.00', '36000.00', '230000.00', '10800.00'), 'le solde rétablit exactement le total');
        self::assertSame('20.00', T::tva('100.00', '20.00', '100.00', '0.00'), 'facture unique = TVA totale');
        self::assertSame('0.00', T::tva('100.00', '20.00', '50.00', '15.00'), 'jamais négative');
        self::assertSame('0.00', T::tva('100.00', '0.00', '40.00', '0.00'), 'devis sans TVA');
    }

    public function test_trois_tranches_somment_exactement_au_total_de_tva(): void
    {
        $tva1 = T::tva('100.00', '20.00', '33.33', '0.00');
        $tva2 = T::tva('100.00', '20.00', '66.66', $tva1);
        $tva3 = T::tva('100.00', '20.00', '100.00', (string) BigDecimal::of($tva1)->plus($tva2));
        self::assertSame(['6.67', '6.66', '6.67'], [$tva1, $tva2, $tva3]);
        self::assertSame('20.00', (string) BigDecimal::of($tva1)->plus($tva2)->plus($tva3)->toScale(2));
    }

    public function test_aucune_derive_darrondi_sur_des_decoupages_aleatoires(): void
    {
        mt_srand(2027);
        for ($essai = 0; $essai < 300; $essai++) {
            $totalHt = (string) BigDecimal::of((string) mt_rand(1000, 99999999))->dividedBy('100', 2);
            $totalTva = (string) BigDecimal::of($totalHt)->multipliedBy(['0', '0.05', '0.2', '0.205'][mt_rand(0, 3)])->toScale(2, \Brick\Math\RoundingMode::HalfUp);
            $nb = mt_rand(1, 6);
            $facteHt = BigDecimal::zero()->toScale(2);
            $facteTva = BigDecimal::zero()->toScale(2);
            for ($k = 1; $k <= $nb; $k++) {
                $reste = BigDecimal::of($totalHt)->minus($facteHt);
                $tranche = $k === $nb || $reste->isLessThanOrEqualTo('0.01')
                    ? $reste : BigDecimal::of(T::htDepuisPourcentage((string) $reste, (string) mt_rand(5, 90)));
                if ($tranche->isLessThanOrEqualTo(0)) {
                    continue;
                }
                $facteHt = $facteHt->plus($tranche);
                $tva = T::tva($totalHt, $totalTva, (string) $facteHt, (string) $facteTva);
                self::assertFalse(BigDecimal::of($tva)->isNegative(), "tranche négative ($essai/$k)");
                $facteTva = $facteTva->plus($tva);
            }
            self::assertSame($totalHt, (string) $facteHt->toScale(2), "HT ($essai)");
            self::assertSame($totalTva, (string) $facteTva->toScale(2), "TVA ($essai) : $totalHt / $totalTva");
        }
    }

    public function test_nature_de_la_tranche(): void
    {
        self::assertSame('solde', T::nature('100.00', '100.00', 1));
        self::assertSame('solde', T::nature('40.00', '40.00', 3));
        self::assertSame('acompte', T::nature('100.00', '30.00', 1));
        self::assertSame('intermediaire', T::nature('70.00', '30.00', 2));
        self::assertSame(12, T::MAX_TRANCHES);
    }

    public function test_categorie_de_relance_et_priorite(): void
    {
        $auj = '2026-11-10';
        $l = static fn (string $validite, ?string $prochaine = null): object => (object) ['date_validite' => $validite, 'prochaine_relance' => $prochaine];
        self::assertSame('expire', RelancesDevis027::categorie($l('2026-11-09'), $auj));
        self::assertSame('echeance', RelancesDevis027::categorie($l('2026-11-10'), $auj));
        self::assertSame('echeance', RelancesDevis027::categorie($l('2026-11-17'), $auj), 'validité dans 7 jours : encore « proche »');
        self::assertSame('rappel', RelancesDevis027::categorie($l('2026-11-18', '2026-11-10'), $auj));
        self::assertSame('rappel', RelancesDevis027::categorie($l('2026-12-30', '2026-11-01'), $auj));
        self::assertSame('sans_reponse', RelancesDevis027::categorie($l('2026-11-18'), $auj));
        self::assertSame('sans_reponse', RelancesDevis027::categorie($l('2026-11-18', '2026-11-12'), $auj), 'rappel pas encore échu');
        self::assertSame('expire', RelancesDevis027::categorie($l('2026-11-09', '2026-11-01'), $auj), 'l’expiration prime sur le rappel');
    }

    public function test_constantes_de_la_regle_de_relance(): void
    {
        self::assertSame([5, 7, 3, 30], [RelancesDevis027::SANS_REPONSE_JOURS, RelancesDevis027::ECHEANCE_JOURS, RelancesDevis027::PAUSE_JOURS, RelancesDevis027::CLOTURE_JOURS]);
        self::assertSame(['telephone', 'email', 'visite', 'whatsapp', 'autre'], array_keys(RelancesDevis027::CANAUX));
        self::assertSame(['echeance', 'rappel', 'expire', 'sans_reponse'], array_keys(RelancesDevis027::CATEGORIES));
    }

    public function test_scripts_de_livraison_sont_idempotents_et_sauvegardent(): void
    {
        $nav = (string) file_get_contents(dirname(__DIR__, 2).'/apply_nav_027.php');
        self::assertStringContainsString("str_contains(\$contenu, 'commercial.devis.relances')", $nav);
        self::assertStringContainsString('.fortitude_backups', $nav);
    }
}
