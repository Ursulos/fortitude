<?php
declare(strict_types=1);

namespace App\Support;

/** Calculs purs des rondes et des incidents (aucun accès base). */
final class CalculRondes031
{
    /** Nombre de rondes attendues pendant une présence : une par période complète de la fréquence (aucune si la ronde est ponctuelle). */
    public static function attendues(int $minutesPresence, ?int $frequenceMin): int
    {
        return $frequenceMin === null || $frequenceMin <= 0 || $minutesPresence <= 0 ? 0 : intdiv($minutesPresence, $frequenceMin);
    }

    /** Taux de réalisation en % (plafonné à 100), ou null quand rien n'était attendu. */
    public static function taux(int $realisees, int $attendues): ?float
    {
        return $attendues <= 0 ? null : min(100.0, round($realisees * 100 / $attendues, 1));
    }

    /** « complete » si tous les points ont été contrôlés (conformes ou en anomalie), « incomplete » dès qu'un point n'a pas été visité. */
    public static function statutExecution(int $nbPoints, int $nbNonVisites): string
    {
        return $nbPoints > 0 && $nbNonVisites === 0 ? 'complete' : 'incomplete';
    }

    /** Priorité du ticket de suivi d'un incident. */
    public static function prioriteTicket(string $gravite): string
    {
        return ['critique' => 'urgente', 'majeure' => 'haute'][$gravite] ?? 'normale';
    }
}
