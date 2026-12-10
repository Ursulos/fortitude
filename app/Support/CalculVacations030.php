<?php
declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/** Calculs purs du gardiennage (aucun accès base) : fenêtres de vacation, heures, retards, repos, charge hebdomadaire. */
final class CalculVacations030
{
    public const TOLERANCE_RETARD_MIN = 15;
    public const REPOS_MIN_HEURES = 11;
    public const HEURES_HEBDO_ALERTE = 48.0;
    public const POINTAGE_AVANCE_HEURES = 2;

    /** Fenêtre d'une vacation : si l'heure de fin n'est pas postérieure à l'heure de début, la vacation finit le lendemain (nuit). */
    public static function fenetre(string $jour, string $heureDebut, string $heureFin): array
    {
        $debut = CarbonImmutable::parse($jour.' '.$heureDebut);
        $fin = CarbonImmutable::parse($jour.' '.$heureFin);
        if ($fin <= $debut) {
            $fin = $fin->addDay();
        }
        return ['debut' => $debut->format('Y-m-d H:i:s'), 'fin' => $fin->format('Y-m-d H:i:s')];
    }

    public static function minutes(string $debut, string $fin): int
    {
        return (int) round((CarbonImmutable::parse($fin)->getTimestamp() - CarbonImmutable::parse($debut)->getTimestamp()) / 60);
    }

    public static function heures(string $debut, string $fin): float
    {
        return round(self::minutes($debut, $fin) / 60, 2);
    }

    /** Minutes de retard à l'arrivée (0 si à l'heure ou en avance, ou si l'arrivée n'est pas encore pointée). */
    public static function retardMinutes(string $debutPrevu, ?string $arrivee): int
    {
        return $arrivee === null ? 0 : max(0, self::minutes($debutPrevu, $arrivee));
    }

    /** Retard au-delà de la tolérance : à l'arrivée pointée, ou — si l'agent n'a pas pointé — à l'instant donné. */
    public static function enRetard(string $debutPrevu, ?string $arrivee, ?string $maintenant = null): bool
    {
        if ($arrivee !== null) {
            return self::retardMinutes($debutPrevu, $arrivee) > self::TOLERANCE_RETARD_MIN;
        }
        return $maintenant !== null && self::minutes($debutPrevu, $maintenant) > self::TOLERANCE_RETARD_MIN;
    }

    /** Repos entre deux vacations d'un même agent inférieur à 11 heures (un chevauchement l'est a fortiori). */
    public static function reposInsuffisant(string $finPrecedente, string $debutSuivante): bool
    {
        return self::minutes($finPrecedente, $debutSuivante) < self::REPOS_MIN_HEURES * 60;
    }

    /** Clé de semaine ISO (lundi → dimanche) d'une date. */
    public static function semaineIso(string $date): string
    {
        return CarbonImmutable::parse($date)->format('o-\WW');
    }

    /**
     * Heures par semaine ISO ; chaque vacation compte dans la semaine de son début.
     *
     * @param list<array{debut: string, fin: string}> $vacations
     * @return array<string, float>
     */
    public static function heuresParSemaine(array $vacations): array
    {
        $total = [];
        foreach ($vacations as $v) {
            $cle = self::semaineIso($v['debut']);
            $total[$cle] = round(($total[$cle] ?? 0.0) + self::heures($v['debut'], $v['fin']), 2);
        }
        ksort($total);
        return $total;
    }
}
