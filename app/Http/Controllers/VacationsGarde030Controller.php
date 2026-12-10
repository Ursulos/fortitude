<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PlanificationGarde030Request;
use App\Models\PosteGarde030;
use App\Services\VacationsGarde030;
use App\Support\AccesGardiennage030;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class VacationsGarde030Controller extends Controller
{
    public function planning(Request $request, VacationsGarde030 $vacations): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'poste_id' => ['nullable', 'integer'], 'agent_id' => ['nullable', 'integer']]);
        $date = $f['date'] ?? now()->toDateString();
        return view('gardiennage030.planning', [
            'planning' => $vacations->semaine($date, isset($f['poste_id']) ? (int) $f['poste_id'] : null, isset($f['agent_id']) ? (int) $f['agent_id'] : null),
            'postes' => PosteGarde030::query()->where('actif', 1)->orderBy('nom')->get(['id', 'nom']), 'agents' => $vacations->agentsActifs(),
            'filtres' => $f, 'peutPlanifier' => AccesGardiennage030::planifier($request->user()), 'aujourdhui' => now()->toDateString(), 'statuts' => VacationsGarde030::STATUTS,
        ]);
    }

    public function creer(PlanificationGarde030Request $request, VacationsGarde030 $vacations): RedirectResponse
    {
        $v = $vacations->creer($request->user(), $request->all());
        return $this->retour($request, substr((string) $v->debut, 0, 10), 'Vacation créée.');
    }

    public function generer(PlanificationGarde030Request $request, VacationsGarde030 $vacations): RedirectResponse
    {
        $r = $vacations->generer($request->user(), $request->all());
        return $this->retour($request, (string) $request->input('du'), $r['creees'].' vacation(s) à pourvoir créée(s) ('.$r['existantes'].' déjà existante(s)).');
    }

    public function affecter(PlanificationGarde030Request $request, int $vacation, VacationsGarde030 $vacations): RedirectResponse
    {
        $agent = $request->input('agent_id');
        $v = $vacations->affecter($request->user(), $vacation, $agent === null || $agent === '' ? null : (int) $agent);
        return $this->retour($request, substr((string) $v->debut, 0, 10), $v->agent_id === null ? 'Vacation remise à pourvoir.' : 'Agent affecté.');
    }

    public function arrivee(PlanificationGarde030Request $request, int $vacation, VacationsGarde030 $vacations): RedirectResponse
    {
        $v = $vacations->pointerArrivee($request->user(), $vacation, $request->input('instant'));
        return $this->retour($request, substr((string) $v->debut, 0, 10), 'Arrivée pointée.');
    }

    public function depart(PlanificationGarde030Request $request, int $vacation, VacationsGarde030 $vacations): RedirectResponse
    {
        $v = $vacations->pointerDepart($request->user(), $vacation, $request->input('instant'));
        return $this->retour($request, substr((string) $v->debut, 0, 10), 'Départ pointé.');
    }

    public function absent(PlanificationGarde030Request $request, int $vacation, VacationsGarde030 $vacations): RedirectResponse
    {
        $rempl = $request->input('remplacant_id');
        $nouvelle = $vacations->marquerAbsent($request->user(), $vacation, (string) $request->input('motif'), $rempl === null || $rempl === '' ? null : (int) $rempl);
        return $this->retour($request, (string) $request->input('date', now()->toDateString()), $nouvelle === null ? 'Absence enregistrée.' : 'Absence enregistrée et remplaçant affecté.');
    }

    public function annuler(PlanificationGarde030Request $request, int $vacation, VacationsGarde030 $vacations): RedirectResponse
    {
        $vacations->annuler($request->user(), $vacation, (string) $request->input('motif'));
        return $this->retour($request, (string) $request->input('date', now()->toDateString()), 'Vacation annulée.');
    }

    private function retour(Request $request, string $date, string $message): RedirectResponse
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : now()->toDateString();
        return redirect()->route('operations.garde.planning', array_filter(['date' => $request->input('date', $date), 'poste_id' => $request->input('poste_filtre')]))->with('succes', $message);
    }
}
