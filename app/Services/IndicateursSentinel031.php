<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Incident031;
use Carbon\CarbonImmutable;

/** Tableau de bord Sentinel : présence (vacations), rondes (mois en cours) et incidents. Lecture seule, société active. */
final class IndicateursSentinel031
{
    /** @return array<string, mixed> */
    public function lire(): array
    {
        $maintenant = CarbonImmutable::now();
        $mois = $maintenant->format('Y-m');
        $debutMois = $maintenant->startOfMonth()->format('Y-m-d H:i:s');
        $depuis90 = $maintenant->subDays(90)->startOfDay()->format('Y-m-d H:i:s');
        $rondes = app(RondesGarde031::class)->tauxRealisation($mois);
        $ouverts = Incident031::query()->where('statut', '!=', 'clos')->selectRaw('gravite, COUNT(*) AS n')->groupBy('gravite')->pluck('n', 'gravite');
        $delai = Incident031::query()->where('statut', 'clos')->where('clos_le', '>=', $depuis90)
            ->selectRaw('AVG(TIMESTAMPDIFF(MINUTE, survenu_le, clos_le)) AS m')->value('m');
        $critiques = Incident031::query()->join('postes_garde_030 as p', 'p.id', '=', 'incidents_031.poste_id')->where('incidents_031.statut', '!=', 'clos')
            ->where('incidents_031.gravite', 'critique')->orderBy('incidents_031.survenu_le')->limit(5)
            ->get(['incidents_031.id', 'incidents_031.type', 'incidents_031.survenu_le', 'incidents_031.statut', 'p.nom as poste_nom']);
        $parPoste = Incident031::query()->join('postes_garde_030 as p', 'p.id', '=', 'incidents_031.poste_id')->where('incidents_031.survenu_le', '>=', $depuis90)
            ->groupBy('incidents_031.poste_id', 'p.nom')->selectRaw('p.nom AS poste, COUNT(*) AS n')->orderByDesc('n')->orderBy('p.nom')->limit(5)->get();
        return [
            'presence' => app(RapportGarde030::class)->indicateurs(),
            'rondes' => ['mois' => $mois, 'taux' => $rondes['total']['taux'], 'attendues' => $rondes['total']['attendues'], 'completes' => $rondes['total']['completes'],
                'incompletes' => $rondes['total']['incompletes'], 'anomalies' => $rondes['total']['anomalies']],
            'incidents' => [
                'ouverts' => (int) $ouverts->sum(), 'critiques' => (int) ($ouverts['critique'] ?? 0), 'majeurs' => (int) ($ouverts['majeure'] ?? 0), 'mineurs' => (int) ($ouverts['mineure'] ?? 0),
                'du_mois' => Incident031::query()->where('survenu_le', '>=', $debutMois)->count(),
                'delai_cloture_h' => $delai === null ? null : round(((float) $delai) / 60, 1),
                'critiques_ouverts' => $critiques->all(), 'par_poste' => $parPoste->map(static fn ($r): array => ['poste' => $r->poste, 'incidents' => (int) $r->n])->all(),
            ],
        ];
    }
}
