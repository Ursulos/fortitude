<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Vacation030;
use App\Support\CalculVacations030 as Calcul;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Heures prévues et prestées par poste et par agent sur un mois (base de contrôle et de facturation), et indicateurs du moment. */
final class RapportGarde030
{
    /**
     * @return array{mois: string, lignes: list<array<string, mixed>>, postes: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public function heures(string $mois, ?int $posteId = null): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mois)) {
            throw ValidationException::withMessages(['mois' => 'Mois invalide (AAAA-MM).']);
        }
        $debut = CarbonImmutable::parse($mois.'-01')->startOfMonth();
        $q = Vacation030::query()->join('postes_garde_030 as p', 'p.id', '=', 'vacations_030.poste_id')->join('clients as c', 'c.id', '=', 'p.client_id')
            ->leftJoin('agents_030 as a', 'a.id', '=', 'vacations_030.agent_id')
            ->whereBetween('vacations_030.debut', [$debut->format('Y-m-d H:i:s'), $debut->endOfMonth()->format('Y-m-d H:i:s')])
            ->where('vacations_030.statut', '!=', 'annulee')
            ->select('vacations_030.*', 'p.nom as poste_nom', 'c.nom as client_nom', 'a.nom as agent_nom', 'a.prenom as agent_prenom', 'a.matricule')
            ->orderBy('p.nom')->orderBy('a.nom')->orderBy('vacations_030.debut');
        if ($posteId !== null) {
            $q->where('vacations_030.poste_id', $posteId);
        }
        $vide = static fn (): array => ['vacations' => 0, 'prevues_h' => 0.0, 'prestees_h' => 0.0, 'absences' => 0, 'retards' => 0, 'retard_min' => 0, 'a_pourvoir' => 0];
        $ajouter = static function (array &$cible, array $delta): void {
            foreach ($delta as $k => $x) {
                $cible[$k] = in_array($k, ['prevues_h', 'prestees_h'], true) ? round($cible[$k] + $x, 2) : $cible[$k] + $x;
            }
        };
        $lignes = [];
        $postes = [];
        $total = $vide();
        foreach ($q->get() as $v) {
            $cle = $v->poste_id.'|'.($v->agent_id ?? 0);
            $lignes[$cle] ??= ['poste' => $v->poste_nom, 'client' => $v->client_nom, 'agent' => $v->agent_id === null ? 'À pourvoir' : $v->agent_prenom.' '.$v->agent_nom,
                'matricule' => $v->matricule] + $vide();
            $postes[$v->poste_id] ??= ['poste' => $v->poste_nom, 'client' => $v->client_nom] + $vide();
            $delta = ['vacations' => 1, 'prevues_h' => Calcul::heures((string) $v->debut, (string) $v->fin)];
            if ($v->statut === 'terminee') {
                $delta['prestees_h'] = Calcul::heures((string) $v->arrivee_le, (string) $v->depart_le);
            }
            if ($v->statut === 'absente') {
                $delta['absences'] = 1;
            }
            if ($v->agent_id === null) {
                $delta['a_pourvoir'] = 1;
            }
            if ($v->arrivee_le !== null && Calcul::retardMinutes((string) $v->debut, (string) $v->arrivee_le) > Calcul::TOLERANCE_RETARD_MIN) {
                $delta['retards'] = 1;
                $delta['retard_min'] = Calcul::retardMinutes((string) $v->debut, (string) $v->arrivee_le);
            }
            $ajouter($lignes[$cle], $delta);
            $ajouter($postes[$v->poste_id], $delta);
            $ajouter($total, $delta);
        }
        return ['mois' => $mois, 'lignes' => array_values($lignes), 'postes' => array_values($postes), 'total' => $total];
    }

    /** CSV pour tableur français : séparateur « ; », encodage UTF-8 avec BOM, décimales à la virgule. */
    public function csv(array $rapport): string
    {
        $f = static fn (float $h): string => number_format($h, 2, ',', '');
        $texte = static fn (?string $s): string => '"'.str_replace('"', '""', ltrim((string) $s, "=+-@\t\r")).'"';
        $sortie = "\xEF\xBB\xBF".implode(';', ['Mois', 'Poste', 'Client', 'Agent', 'Matricule', 'Vacations', 'Heures prévues', 'Heures prestées', 'Absences', 'Retards', 'Minutes de retard'])."\r\n";
        foreach ($rapport['lignes'] as $l) {
            $sortie .= implode(';', [$rapport['mois'], $texte($l['poste']), $texte($l['client']), $texte($l['agent']), $texte($l['matricule']), $l['vacations'],
                $f($l['prevues_h']), $f($l['prestees_h']), $l['absences'], $l['retards'], $l['retard_min']])."\r\n";
        }
        $t = $rapport['total'];
        return $sortie.implode(';', [$rapport['mois'], '"TOTAL"', '""', '""', '""', $t['vacations'], $f($t['prevues_h']), $f($t['prestees_h']), $t['absences'], $t['retards'], $t['retard_min']])."\r\n";
    }

    /** @return array<string, int|float> */
    public function indicateurs(): array
    {
        $maintenant = CarbonImmutable::now();
        $v = static fn () => Vacation030::query();
        $mois = $maintenant->startOfMonth();
        $prestees = $v()->where('statut', 'terminee')->whereBetween('debut', [$mois->format('Y-m-d H:i:s'), $mois->endOfMonth()->format('Y-m-d H:i:s')])
            ->selectRaw('COALESCE(SUM(TIMESTAMPDIFF(MINUTE, arrivee_le, depart_le)), 0) AS m')->value('m');
        return [
            'en_service' => $v()->where('statut', 'en_cours')->count(),
            'aujourdhui' => $v()->where('statut', '!=', 'annulee')->whereBetween('debut', [$maintenant->toDateString().' 00:00:00', $maintenant->toDateString().' 23:59:59'])->count(),
            'a_pourvoir_7j' => $v()->where('statut', 'planifiee')->whereNull('agent_id')->whereBetween('debut', [$maintenant->format('Y-m-d H:i:s'), $maintenant->addDays(7)->format('Y-m-d H:i:s')])->count(),
            'non_pointees' => $v()->where('statut', 'planifiee')->whereNotNull('agent_id')->where('debut', '<', $maintenant->subMinutes(Calcul::TOLERANCE_RETARD_MIN)->format('Y-m-d H:i:s'))
                ->where('fin', '>', $maintenant->format('Y-m-d H:i:s'))->count(),
            'habilitations_proches' => app(AgentsGarde030::class)->habilitationsProches()->count(),
            'heures_mois' => round(((int) $prestees) / 60, 2),
        ];
    }
}
