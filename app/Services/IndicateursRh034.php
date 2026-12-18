<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Conge034;
use App\Models\Salarie034;
use Carbon\CarbonImmutable;

/** Tableau de bord RH d'une société : effectif, congés du jour, demandes en attente, échéances de contrats. Lecture seule. */
final class IndicateursRh034
{
    /** @return array{effectif:int, par_contrat: array<string,int>, en_conge:int, demandes_attente:int, echeances:int, entrees_mois:int, sorties_mois:int} */
    public function lire(): array
    {
        $aujourdhui = CarbonImmutable::now()->toDateString();
        $debutMois = CarbonImmutable::now()->startOfMonth()->toDateString();
        $finMois = CarbonImmutable::now()->endOfMonth()->toDateString();
        $parContrat = Salarie034::query()->where('statut', 'actif')->selectRaw('type_contrat, COUNT(*) AS n')->groupBy('type_contrat')->pluck('n', 'type_contrat');

        return [
            'effectif' => (int) $parContrat->sum(),
            'par_contrat' => $parContrat->map(static fn ($n): int => (int) $n)->all(),
            'en_conge' => Conge034::query()->where('statut', 'approuve')->where('debut', '<=', $aujourdhui)->where('fin', '>=', $aujourdhui)->distinct()->count('salarie_id'),
            'demandes_attente' => Conge034::query()->where('statut', 'demande')->count(),
            'echeances' => app(SalariesRh034::class)->echeances()->count(),
            'entrees_mois' => Salarie034::query()->whereBetween('date_entree', [$debutMois, $finMois])->count(),
            'sorties_mois' => Salarie034::query()->whereBetween('date_sortie', [$debutMois, $finMois])->count(),
        ];
    }
}
