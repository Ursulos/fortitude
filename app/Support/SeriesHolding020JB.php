<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Prépare uniquement les séries de présentation à partir du rapport Holding
 * déjà calculé et autorisé. Aucune requête supplémentaire ni arrondi métier.
 */
final class SeriesHolding020JB
{
    /**
     * @param array<string,mixed> $rapport Rapport de ConsolidationHolding
     * @return array<string, list<array{label:string,values:list<mixed>}>>
     */
    public static function depuisRapport(array $rapport, int $annee): array
    {
        $situation = $rapport['total']['situation'];

        return [
            'mensuelHolding020j' => array_map(
                static fn (array $mois): array => [
                    'label' => sprintf('%02d', (int) $mois['mois']),
                    'values' => [$mois['facture_n'], $mois['facture_n1']],
                ],
                $rapport['mensuel']
            ),
            'societesHolding020j' => array_map(
                static fn (array $societe): array => [
                    'label' => (string) $societe['nom'],
                    'values' => [$societe['annuel'][$annee]['facture_ttc']],
                ],
                $rapport['societes']
            ),
            'retardsHolding020j' => [
                ['label' => '0–30 j', 'values' => [$situation['tranche_0_30']]],
                ['label' => '31–60 j', 'values' => [$situation['tranche_31_60']]],
                ['label' => '+60 j', 'values' => [$situation['tranche_plus_60']]],
            ],
        ];
    }
}
