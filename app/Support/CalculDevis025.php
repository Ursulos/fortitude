<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Calculs de devis en décimal exact (jamais de flottant). Arrondi au centime, demi supérieur, ligne par ligne.
 * Les montants sont des chaînes décimales à 2 décimales ; les taux de TVA sont des fractions (0.2000 = 20 %).
 */
final class CalculDevis025
{
    public const FREQUENCES = ['ponctuel', 'mensuel', 'trimestriel', 'annuel'];
    public const PERIODICITES = ['mensuel' => 1, 'trimestriel' => 3, 'semestriel' => 6, 'annuel' => 12];
    private const MOIS_FREQUENCE = ['mensuel' => 1, 'trimestriel' => 3, 'annuel' => 12];

    /** @return array{ht: string, tva: string} */
    public static function ligne(string $quantite, string $prixUnitaireHt, string $remisePourcent, string $tvaTaux): array
    {
        $ht = BigDecimal::of($quantite)->multipliedBy($prixUnitaireHt)
            ->multipliedBy(BigDecimal::of('100')->minus($remisePourcent))->dividedBy('100', 2, RoundingMode::HalfUp);
        $tva = $ht->multipliedBy($tvaTaux)->toScale(2, RoundingMode::HalfUp);
        return ['ht' => (string) $ht, 'tva' => (string) $tva];
    }

    /** @param list<array{ht: string, tva: string}> $lignes @return array{ht: string, tva: string, ttc: string} */
    public static function totaux(array $lignes): array
    {
        $ht = BigDecimal::zero()->toScale(2);
        $tva = BigDecimal::zero()->toScale(2);
        foreach ($lignes as $l) {
            $ht = $ht->plus($l['ht']);
            $tva = $tva->plus($l['tva']);
        }
        return ['ht' => (string) $ht, 'tva' => (string) $tva, 'ttc' => (string) $ht->plus($tva)];
    }

    /** Montant récurrent par période de contrat : chaque ligne récurrente est ramenée à la période choisie. */
    public static function montantParPeriode(array $lignes, string $periodicite): string
    {
        $pas = self::PERIODICITES[$periodicite] ?? throw new \InvalidArgumentException('Périodicité inconnue.');
        $somme = BigDecimal::zero();
        foreach ($lignes as $l) {
            $mois = self::MOIS_FREQUENCE[$l['frequence']] ?? null;
            if ($mois === null) {
                continue;
            }
            $somme = $somme->plus(BigDecimal::of($l['total_ht'])->multipliedBy($pas)->dividedBy($mois, 10, RoundingMode::HalfUp));
        }
        return (string) $somme->toScale(2, RoundingMode::HalfUp);
    }

    /** Total HT des lignes ponctuelles (à facturer une fois, hors contrat). */
    public static function totalPonctuel(array $lignes): string
    {
        $somme = BigDecimal::zero()->toScale(2);
        foreach ($lignes as $l) {
            if ($l['frequence'] === 'ponctuel') {
                $somme = $somme->plus($l['total_ht']);
            }
        }
        return (string) $somme;
    }

    public static function aRecurrent(array $lignes): bool
    {
        foreach ($lignes as $l) {
            if (isset(self::MOIS_FREQUENCE[$l['frequence']])) {
                return true;
            }
        }
        return false;
    }

    /** Périodicité de contrat la plus naturelle : celle de la ligne récurrente la plus fréquente, sinon mensuel. */
    public static function periodiciteSuggeree(array $lignes): string
    {
        $comptes = [];
        foreach ($lignes as $l) {
            if (isset(self::MOIS_FREQUENCE[$l['frequence']])) {
                $comptes[$l['frequence']] = ($comptes[$l['frequence']] ?? 0) + 1;
            }
        }
        if ($comptes === []) {
            return 'mensuel';
        }
        arsort($comptes);
        return array_key_first($comptes);
    }
}
