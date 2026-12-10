<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class IndicateursCommerciaux021K
{
    public static function somme(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale(2, RoundingMode::HalfUp);
    }

    public static function pourcentage(string $realise, string $objectif): ?float
    {
        if (BigDecimal::of($objectif)->isZero() || BigDecimal::of($objectif)->isNegative()) { return null; }
        return round((float) $realise / (float) $objectif * 100, 1);
    }

    public static function equivalenceMensuelle(string $montant, string $periodicite): string
    {
        $diviseur = ['mensuel'=>1,'trimestriel'=>3,'semestriel'=>6,'annuel'=>12][$periodicite] ?? null;
        if ($diviseur === null) { throw new \InvalidArgumentException('Périodicité inconnue.'); }
        return (string) BigDecimal::of($montant)->dividedBy($diviseur, 2, RoundingMode::HalfUp);
    }

    public static function dates(string $du, string $au): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$du) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$au)) {
            throw new \InvalidArgumentException('Mois invalide.');
        }
        $debut = \DateTimeImmutable::createFromFormat('!Y-m-d', $du.'-01');
        $fin = \DateTimeImmutable::createFromFormat('!Y-m-d', $au.'-01');
        if (!$debut || !$fin || $debut > $fin || (int)$debut->diff($fin)->format('%y')*12 + (int)$debut->diff($fin)->format('%m') > 23) {
            throw new \InvalidArgumentException('Période limitée à 24 mois consécutifs.');
        }
        return [$debut->format('Y-m-d'),$fin->modify('last day of this month')->format('Y-m-d')];
    }
}
