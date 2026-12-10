<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GestionGarde030Request;
use App\Models\Agent030;
use App\Services\AgentsGarde030;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class AgentsGarde030Controller extends Controller
{
    private const CHAMPS = ['matricule', 'nom', 'prenom', 'telephone', 'user_id', 'qualification', 'habilitation_jusqu_au', 'date_entree', 'observations'];

    public function index(Request $request, AgentsGarde030 $agents): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(AgentsGarde030::STATUTS))], 'q' => ['nullable', 'string', 'max:60']]);
        return view('gardiennage030.agents', ['agents' => $agents->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f,
            'peutGerer' => AccesGardiennage030::gerer($request->user()), 'statuts' => AgentsGarde030::STATUTS, 'aujourdhui' => now()->toDateString(),
            'proche' => now()->addDays(AgentsGarde030::HABILITATION_PROCHE_JOURS)->toDateString()]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        return view('gardiennage030.agent_formulaire', ['agent' => null, 'valeurs' => ['date_entree' => now()->toDateString()], 'utilisateurs' => $this->utilisateurs($request)]);
    }

    public function store(GestionGarde030Request $request, AgentsGarde030 $agents): RedirectResponse
    {
        $a = $agents->creer($request->user(), $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.agents')->with('succes', 'Agent '.$a->prenom.' '.$a->nom.' enregistré.');
    }

    public function edit(Request $request, int $agent): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        $a = Agent030::query()->findOrFail($agent);
        return view('gardiennage030.agent_formulaire', ['agent' => $a, 'valeurs' => $a->getAttributes(), 'utilisateurs' => $this->utilisateurs($request)]);
    }

    public function update(GestionGarde030Request $request, int $agent, AgentsGarde030 $agents): RedirectResponse
    {
        $agents->modifier($request->user(), $agent, $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.agents')->with('succes', 'Fiche agent mise à jour.');
    }

    public function statut(GestionGarde030Request $request, int $agent, AgentsGarde030 $agents): RedirectResponse
    {
        $agents->changerStatut($request->user(), $agent, (string) $request->input('statut'), $request->input('date_sortie'));
        return redirect()->route('operations.garde.agents')->with('succes', 'Statut de l’agent enregistré.');
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function utilisateurs(Request $request)
    {
        return DB::table('user_societes as us')->join('users as u', 'u.id', '=', 'us.user_id')->where('us.societe_id', SocieteActive::id($request->user()))
            ->whereNull('us.mandat_id')->where('u.actif', 1)->distinct()->orderBy('u.nom')->get(['u.id', 'u.nom']);
    }
}
