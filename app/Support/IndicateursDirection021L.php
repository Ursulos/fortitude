<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class IndicateursDirection021L
{
    public static function ajouter(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale(2,RoundingMode::HalfUp);
    }

    public static function produit(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->multipliedBy($b)->toScale(2,RoundingMode::HalfUp);
    }

    public static function somme(iterable $lignes, string $champ): string
    {
        $resultat='0.00';
        foreach ($lignes as $ligne) { $resultat=self::ajouter($resultat,(string)($ligne->{$champ}??'0')); }
        return $resultat;
    }

    public static function variation(string $actuel, string $precedent): ?float
    {
        if (BigDecimal::of($precedent)->isZero()) { return null; }
        return round(((float)$actuel - (float)$precedent) / (float)$precedent * 100,1);
    }

    /** Jamais de max(1, ...[]) : permet des séries mensuelles vides. */
    public static function maximum(array $mois): float
    {
        return max(array_merge([1.0], array_map(static fn(array $m): float => max(0.0,(float)$m['ht']),$mois)));
    }

    public static function consolidation(array $rapports): array
    {
        $cles=['facture_ht','encaisse_credite','decaisse_ttc','impaye_echu','total_du',
            'resultat_provisoire','production_validee_ht','recurrent_expose_mensuel','stock_valeur_indicative','materiel_installe'];
        $totaux=array_fill_keys($cles,'0.00');
        $compteurs=['resiliations'=>0,'dossiers_restitution'=>0,'articles_alerte'=>0,
            'tickets_ouverts'=>0,'proformas_non_attribuees'=>0];
        foreach ($rapports as $rapport) {
            foreach ($cles as $cle) { $totaux[$cle]=self::ajouter($totaux[$cle],$rapport[$cle]); }
            foreach ($compteurs as $cle=>$_) { $compteurs[$cle]+=$rapport[$cle]; }
        }
        return $totaux+$compteurs;
    }
}
