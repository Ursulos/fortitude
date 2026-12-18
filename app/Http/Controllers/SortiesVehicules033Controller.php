<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\PlanificationGarde030Request;
use App\Models\Agent030;
use App\Models\Incident031;
use App\Models\PosteGarde030;
use App\Models\Vehicule033;
use App\Services\SortiesVehicules033;
use App\Services\VehiculesGarde033;
use App\Support\AccesGardiennage030;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class SortiesVehicules033Controller extends Controller
{
    public function index(Request $request, SortiesVehicules033 $sorties): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(SortiesVehicules033::STATUTS))], 'vehicule_id' => ['nullable', 'integer'],
            'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d']]);

        return view('gardiennage033.sorties', ['sorties' => $sorties->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f,
            'vehicules' => Vehicule033::query()->where('statut', 'actif')->orderBy('libelle')->get(['id', 'immatriculation', 'libelle', 'kilometrage']),
            'tousVehicules' => Vehicule033::query()->orderBy('libelle')->get(['id', 'immatriculation', 'libelle']),
            'agents' => Agent030::query()->where('statut', 'actif')->orderBy('nom')->get(['id', 'nom', 'prenom']),
            'postes' => PosteGarde030::query()->where('actif', 1)->orderBy('nom')->get(['id', 'nom']),
            'incidents' => Incident031::query()->where('statut', '!=', 'clos')->orderByDesc('survenu_le')->limit(50)->get(['id', 'type', 'survenu_le']),
            'motifs' => SortiesVehicules033::MOTIFS, 'statuts' => SortiesVehicules033::STATUTS, 'types' => VehiculesGarde033::TYPES,
            'peutPlanifier' => AccesGardiennage030::planifier($request->user()), 'maintenant' => now()->format('Y-m-d\TH:i')]);
    }

    public function store(PlanificationGarde030Request $request, SortiesVehicules033 $sorties): RedirectResponse
    {
        $s = $sorties->demarrer($request->user(), $request->only(['vehicule_id', 'agent_id', 'motif', 'objet', 'depart_le', 'km_depart', 'poste_id', 'incident_id']));

        return redirect()->route('operations.garde.sorties')->with('succes', 'Sortie n° '.$s->id.' enregistrée.');
    }

    public function terminer(PlanificationGarde030Request $request, int $sortie, SortiesVehicules033 $sorties): RedirectResponse
    {
        $sorties->terminer($request->user(), $sortie, $request->only(['km_retour', 'retour_le', 'observations']));

        return redirect()->route('operations.garde.sorties')->with('succes', 'Retour enregistré.');
    }

    public function annuler(PlanificationGarde030Request $request, int $sortie, SortiesVehicules033 $sorties): RedirectResponse
    {
        $sorties->annuler($request->user(), $sortie, $request->input('motif_annulation'));

        return redirect()->route('operations.garde.sorties')->with('succes', 'Sortie annulée.');
    }
}
