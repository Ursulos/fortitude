<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PlanificationGarde030Request;
use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Services\IncidentsGarde031;
use App\Support\AccesGardiennage030;
use App\Support\AccesOperations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class IncidentsGarde031Controller extends Controller
{
    private const CHAMPS = ['poste_id', 'survenu_le', 'type', 'gravite', 'description', 'mesures_prises', 'vacation_id', 'agent_id', 'execution_id'];

    public function index(Request $request, IncidentsGarde031 $incidents): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(IncidentsGarde031::STATUTS))], 'gravite' => ['nullable', Rule::in(array_keys(IncidentsGarde031::GRAVITES))],
            'type' => ['nullable', Rule::in(array_keys(IncidentsGarde031::TYPES))], 'poste_id' => ['nullable', 'integer'], 'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d']]);
        return view('gardiennage031.incidents', ['incidents' => $incidents->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f,
            'postes' => PosteGarde030::query()->orderBy('nom')->get(['id', 'nom']), 'agents' => Agent030::query()->orderBy('nom')->get(['id', 'nom', 'prenom']),
            'types' => IncidentsGarde031::TYPES, 'gravites' => IncidentsGarde031::GRAVITES, 'statuts' => IncidentsGarde031::STATUTS,
            'peutPlanifier' => AccesGardiennage030::planifier($request->user()), 'maintenant' => now()->format('Y-m-d\TH:i')]);
    }

    public function store(PlanificationGarde030Request $request, IncidentsGarde031 $incidents): RedirectResponse
    {
        $i = $incidents->declarer($request->user(), $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.incidents.show', $i->id)->with('succes', 'Incident enregistré dans la main courante.');
    }

    public function show(Request $request, int $incident, IncidentsGarde031 $incidents): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $i = $incidents->detail($incident);
        return view('gardiennage031.incident', ['i' => $i, 'types' => IncidentsGarde031::TYPES, 'gravites' => IncidentsGarde031::GRAVITES, 'statuts' => IncidentsGarde031::STATUTS,
            'peutPlanifier' => AccesGardiennage030::planifier($request->user()), 'peutClore' => $i->gravite === 'mineure' ? AccesGardiennage030::planifier($request->user()) : AccesGardiennage030::gerer($request->user()),
            'peutOuvrirTicket' => AccesGardiennage030::planifier($request->user()) && AccesOperations::ecrire($request->user())]);
    }

    public function statut(PlanificationGarde030Request $request, int $incident, IncidentsGarde031 $incidents): RedirectResponse
    {
        $incidents->changerStatut($request->user(), $incident, (string) $request->input('statut'), $request->input('mesure'));
        return redirect()->route('operations.garde.incidents.show', $incident)->with('succes', 'Statut de l’incident enregistré.');
    }

    public function mesure(PlanificationGarde030Request $request, int $incident, IncidentsGarde031 $incidents): RedirectResponse
    {
        $incidents->ajouterMesure($request->user(), $incident, (string) $request->input('mesure'));
        return redirect()->route('operations.garde.incidents.show', $incident)->with('succes', 'Mesure ajoutée.');
    }

    public function ticket(PlanificationGarde030Request $request, int $incident, IncidentsGarde031 $incidents): RedirectResponse
    {
        $i = $incidents->ouvrirTicket($request->user(), $incident);
        return redirect()->route('operations.garde.incidents.show', $i->id)->with('succes', 'Ticket d’intervention ouvert pour cet incident.');
    }
}
