<?php
declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/** Calculs purs de planning et de délais (aucun accès base) : semaines, chevauchements, classement des délais d'intervention. */
final class CalculPlanning029
{
    /** Part du délai consommée à partir de laquelle un ticket ouvert est « à risque ». */
    public const SEUIL_RISQUE = 0.75;

    /** @return array{debut: string, fin: string, jours: list<string>, precedente: string, suivante: string} semaine du lundi au dimanche */
    public static function semaine(string $date): array
    {
        $lundi = CarbonImmutable::parse($date)->startOfWeek(CarbonImmutable::MONDAY);
        $jours = [];
        for ($i = 0; $i < 7; $i++) {
            $jours[] = $lundi->addDays($i)->toDateString();
        }
        return ['debut' => $jours[0], 'fin' => $jours[6], 'jours' => $jours,
            'precedente' => $lundi->subWeek()->toDateString(), 'suivante' => $lundi->addWeek()->toDateString()];
    }

    public static function fin(string $debut, int $dureeMin): string
    {
        return CarbonImmutable::parse($debut)->addMinutes($dureeMin)->format('Y-m-d H:i:s');
    }

    /** Deux plages se chevauchent si l'une commence avant la fin de l'autre ; des plages qui se touchent ne se chevauchent pas. */
    public static function chevauche(string $debutA, int $dureeA, string $debutB, int $dureeB): bool
    {
        $a0 = CarbonImmutable::parse($debutA)->getTimestamp();
        $b0 = CarbonImmutable::parse($debutB)->getTimestamp();
        return $a0 < $b0 + $dureeB * 60 && $b0 < $a0 + $dureeA * 60;
    }

    /** « ok », « a_risque » (75 % du délai consommé) ou « en_retard » (délai dépassé) pour un ticket encore ouvert. */
    public static function classerSla(float $ecouleHeures, int $cibleHeures): string
    {
        if ($ecouleHeures > $cibleHeures) {
            return 'en_retard';
        }
        return $ecouleHeures >= $cibleHeures * self::SEUIL_RISQUE ? 'a_risque' : 'ok';
    }

    /** Arrondit à la prochaine tranche de 15 minutes (une heure pile reste inchangée). */
    public static function arrondirQuartHeure(CarbonImmutable $instant): CarbonImmutable
    {
        $instant = $instant->setSecond(0);
        $reste = ((int) $instant->format('i')) % 15;
        return $reste === 0 ? $instant : $instant->addMinutes(15 - $reste);
    }

    public static function heures(string $de, string $a): float
    {
        return round((CarbonImmutable::parse($a)->getTimestamp() - CarbonImmutable::parse($de)->getTimestamp()) / 3600, 1);
    }
}
